<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_AgentRunner
 *
 * Реализует двухфазный агентный цикл:
 *
 * Фаза ANALYZE:
 *   Агент получает сырые данные, вызывает get_site_context(), анализирует
 *   структуру сайта и возвращает расширенный план (массив шагов с полями:
 *   slug, post_type, priority, content_hints, target_audience, estimated_sections).
 *   Никаких изменений на сайте не происходит.
 *
 * Фаза EXECUTE:
 *   Агент получает утверждённый (и отредактированный пользователем) план,
 *   выполняет его пошагово: создаёт черновики через create_draft_page() /
 *   update_draft_page(), затем ОБЯЗАТЕЛЬНО вызывает verify_draft() для
 *   самопроверки каждой страницы и при необходимости исправляет.
 *   Возвращает пошаговый лог и список черновиков с preview_url.
 *   Публикация НЕ происходит — только черновики.
 *
 * v3.0 Изменения:
 *   - [v3] Расширенная схема плана: slug, post_type, priority, content_hints,
 *           target_audience, estimated_sections
 *   - [v3] Саморефлексия агента: verify_draft() после каждого шага выполнения
 *   - [v3] Промпт выполнения требует пошаговой работы с самопроверкой
 */
class AIPG_AgentRunner {

    /** Максимум итераций tool-calling в одном цикле (защита от зацикливания) */
    const MAX_ITERATIONS = 12;

    /* ═══════════════════════════════════════════════════════════
       ФАЗА 1 — АНАЛИЗ И СОСТАВЛЕНИЕ ПЛАНА
    ═══════════════════════════════════════════════════════════ */

    /**
     * Анализирует сырые данные и возвращает план действий.
     *
     * @param string   $raw_data          Сырые данные от пользователя.
     * @param callable $progress_callback Опциональный callback для обновления прогресса.
     * @return array|WP_Error
     */
    public static function analyze( $raw_data, $progress_callback = null ) {

        // [УЛУЧШ 5] Устанавливаем callback для log_progress
        if ( is_callable( $progress_callback ) ) {
            AIPG_AgentTools::set_progress_callback( $progress_callback );
        }

        $site_url = get_site_url();

        $system_prompt = <<<PROMPT
Ты — ИИ-агент для управления контентом WordPress-сайта.

ТВОЯ ЗАДАЧА НА ЭТОМ ЭТАПЕ:
1. Вызови get_site_context() чтобы изучить текущую структуру сайта.
2. Проанализируй сырые данные пользователя.
3. Составь МАКСИМАЛЬНО ДЕТАЛЬНЫЙ план изменений.
4. Верни финальный ответ СТРОГО в формате JSON (без markdown, только чистый JSON):

{
  "summary": "Краткое описание что будет сделано (1-2 предложения)",
  "plan": [
    {
      "step": 1,
      "action": "create",
      "title": "Заголовок страницы",
      "slug": "predlagaemyj-url",
      "post_type": "page",
      "priority": "high",
      "description": "Что именно будет создано/изменено и зачем",
      "content_hints": ["Блок 1: Заголовок и подзаголовок", "Блок 2: Список преимуществ", "Блок 3: CTA-кнопка"],
      "target_audience": "Описание целевой аудитории этой страницы",
      "estimated_sections": 4,
      "icon": "dashicons-plus-alt",
      "existing_post_id": null
    }
  ]
}

ПРАВИЛА:
- action: "create" (новая страница) или "update" (обновить существующую).
- slug: предлагаемый URL-slug на латинице (без слешей). Для "update" — текущий slug страницы.
- post_type: "page" или "post".
- priority: "high" (критично), "medium" (важно), "low" (желательно).
- content_hints: массив строк — что должно быть на странице (разделы, блоки, ключевые тезисы).
- target_audience: для кого эта страница.
- estimated_sections: примерное количество смысловых блоков.
- icon: dashicons-plus-alt, dashicons-edit, dashicons-admin-page, dashicons-welcome-write-blog, dashicons-businessman, dashicons-products, dashicons-phone, dashicons-location, dashicons-awards, dashicons-portfolio.
- existing_post_id: ID существующей записи (для action="update"), иначе null.
- Базовый URL сайта: {$site_url}

НЕ создавай и НЕ изменяй страницы на этом этапе — только планируй!
PROMPT;

        $messages = [
            [ 'role' => 'system', 'content' => $system_prompt ],
            [ 'role' => 'user',   'content' => "Сырые данные для анализа:\n\n" . $raw_data ],
        ];

        $total_usage = [ 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0 ];

        // Агентный цикл — только для read-only инструментов на этапе анализа
        for ( $i = 0; $i < self::MAX_ITERATIONS; $i++ ) {

            $result = ProTalkRouterService::chat(
                $messages,
                null,
                0.4,
                2048,
                AIPG_AgentTools::get_tools_schema(),
                'auto'
            );

            if ( is_wp_error( $result ) ) {
                return $result;
            }

            // Накапливаем usage
            self::accumulate_usage( $total_usage, $result['usage'] );

            // Если нет tool_calls — агент дал финальный ответ
            if ( empty( $result['tool_calls'] ) ) {
                // [УЛУЧШ 4] Очищаем markdown-обёртку перед JSON-парсингом
                $json_string = self::strip_markdown_json( $result['content'] );
                $plan_data = json_decode( $json_string, true );

                if ( empty( $plan_data['plan'] ) ) {
                    return new WP_Error(
                        'ptaicb_bad_plan',
                        'Агент не смог составить план. Ответ: ' . $result['content']
                    );
                }

                return [
                    'plan'    => $plan_data['plan'],
                    'summary' => $plan_data['summary'] ?? '',
                    'usage'   => $total_usage,
                ];
            }

            // Добавляем ответ ассистента с tool_calls в историю
            $messages[] = [
                'role'       => 'assistant',
                'content'    => $result['content'],
                'tool_calls' => $result['tool_calls'],
            ];

            // Выполняем каждый вызванный инструмент
            foreach ( $result['tool_calls'] as $tool_call ) {
                $fn_name = $tool_call['function']['name'] ?? '';
                $fn_args = json_decode( $tool_call['function']['arguments'] ?? '{}', true ) ?: [];

                // На этапе анализа разрешаем только read-only инструменты
                // [УЛУЧШ 1] Добавлен search_content
                if ( ! in_array( $fn_name, [ 'get_site_context', 'get_page_content', 'get_media_files', 'search_content' ], true ) ) {
                    $tool_result = [ 'error' => "Инструмент {$fn_name} недоступен на этапе анализа." ];
                } else {
                    $tool_result = AIPG_AgentTools::dispatch( $fn_name, $fn_args );
                }

                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tool_call['id'],
                    'content'      => wp_json_encode( $tool_result ),
                ];
            }
        }

        return new WP_Error( 'ptaicb_max_iter', 'Агент превысил лимит итераций при анализе.' );
    }

    /* ═══════════════════════════════════════════════════════════
       ФАЗА 2 — ВЫПОЛНЕНИЕ ПЛАНА (создание черновиков)
    ═══════════════════════════════════════════════════════════ */

    /**
     * Выполняет утверждённый план: создаёт/обновляет черновики страниц.
     *
     * @param string   $raw_data          Исходные сырые данные.
     * @param array    $plan              Утверждённый план из analyze().
     * @param string   $summary           Резюме плана.
     * @param callable $progress_callback Опциональный callback для обновления прогресса.
     * @return array|WP_Error
     */
    public static function execute( $raw_data, array $plan, $summary, $progress_callback = null ) {

        // [УЛУЧШ 5] Устанавливаем callback для log_progress
        if ( is_callable( $progress_callback ) ) {
            AIPG_AgentTools::set_progress_callback( $progress_callback );
        }

        $plan_json = wp_json_encode( $plan, JSON_UNESCAPED_UNICODE );

        $system_prompt = <<<'PROMPT'
Ты — ИИ-агент для управления контентом WordPress-сайта.

ТВОЯ ЗАДАЧА НА ЭТОМ ЭТАПЕ:
Выполни утверждённый план: создай или обнови страницы через инструменты.

ПРАВИЛА ВЫПОЛНЕНИЯ:
- Используй create_draft_page() для новых страниц (статус будет "draft", НЕ publish).
- Используй update_draft_page() для обновления существующих страниц.
- НЕ вызывай publish_page() — публикация произойдёт позже после подтверждения пользователя.
- Создавай качественный, структурированный HTML-контент. Используй семантические теги: h1-h3, p, ul/ol, section, div с классами.
- Учитывай поля плана: content_hints (что должно быть на странице), target_audience (для кого), estimated_sections (сколько блоков).
- Вызывай log_progress() перед началом каждого шага и после его завершения.

ОБЯЗАТЕЛЬНАЯ САМОРЕФЛЕКСИЯ (для каждого шага):
1. Создай черновик через create_draft_page() или update_draft_page().
2. Сразу после создания вызови verify_draft(post_id) — прочитай созданный контент.
3. Проверь: соответствует ли контент заданию из плана? Все ли разделы из content_hints присутствуют?
4. Если контент неполный или не соответствует — вызови update_draft_page() и исправь.
5. Только после успешной проверки переходи к следующему шагу.

После выполнения ВСЕХ шагов верни финальный ответ СТРОГО в формате JSON:

{
  "log": [
    {
      "step": 1,
      "title": "Заголовок страницы",
      "status": "done",
      "message": "Черновик создан и проверен успешно",
      "post_id": 42,
      "preview_url": "https://...",
      "verified": true,
      "verification_notes": "Все разделы присутствуют, контент соответствует заданию"
    }
  ],
  "drafts": [
    { "post_id": 42, "title": "Заголовок", "preview_url": "https://...", "step": 1 }
  ]
}
PROMPT;

        $messages = [
            [ 'role' => 'system', 'content' => $system_prompt ],
            [
                'role'    => 'user',
                'content' => "Исходные данные:\n{$raw_data}\n\n"
                           . "Резюме плана: {$summary}\n\n"
                           . "Утверждённый план (JSON):\n{$plan_json}\n\n"
                           . "Выполни план шаг за шагом.",
            ],
        ];

        $total_usage = [ 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0 ];

        // Инструменты, разрешённые на этапе выполнения (без publish_page)
        // [v3] Добавлен verify_draft для саморефлексии агента
        $allowed_tools = [
            'get_site_context',
            'get_page_content',
            'create_draft_page',
            'update_draft_page',
            'delete_draft',
            'search_content',
            'log_progress',
            'verify_draft',
        ];

        for ( $i = 0; $i < self::MAX_ITERATIONS; $i++ ) {

            $result = ProTalkRouterService::chat(
                $messages,
                null,
                0.5,
                4096,
                AIPG_AgentTools::get_tools_schema(),
                'auto'
            );

            if ( is_wp_error( $result ) ) {
                return $result;
            }

            self::accumulate_usage( $total_usage, $result['usage'] );

            // Финальный ответ без tool_calls
            if ( empty( $result['tool_calls'] ) ) {
                // [УЛУЧШ 4] Очищаем markdown-обёртку перед JSON-парсингом
                $json_string = self::strip_markdown_json( $result['content'] );
                $exec_data = json_decode( $json_string, true );

                if ( empty( $exec_data['log'] ) ) {
                    return new WP_Error(
                        'ptaicb_bad_exec',
                        'Агент не вернул лог выполнения. Ответ: ' . $result['content']
                    );
                }

                return [
                    'log'    => $exec_data['log'],
                    'drafts' => $exec_data['drafts'] ?? [],
                    'usage'  => $total_usage,
                ];
            }

            // Добавляем ответ ассистента
            $messages[] = [
                'role'       => 'assistant',
                'content'    => $result['content'],
                'tool_calls' => $result['tool_calls'],
            ];

            // Выполняем инструменты
            foreach ( $result['tool_calls'] as $tool_call ) {
                $fn_name = $tool_call['function']['name'] ?? '';
                $fn_args = json_decode( $tool_call['function']['arguments'] ?? '{}', true ) ?: [];

                if ( ! in_array( $fn_name, $allowed_tools, true ) ) {
                    $tool_result = [ 'error' => "Инструмент {$fn_name} недоступен на этапе выполнения." ];
                } else {
                    $tool_result = AIPG_AgentTools::dispatch( $fn_name, $fn_args );
                }

                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tool_call['id'],
                    'content'      => wp_json_encode( $tool_result ),
                ];
            }
        }

        return new WP_Error( 'ptaicb_max_iter', 'Агент превысил лимит итераций при выполнении.' );
    }

    /* ═══════════════════════════════════════════════════════════
       ВСПОМОГАТЕЛЬНЫЕ МЕТОДЫ
    ═══════════════════════════════════════════════════════════ */

    private static function accumulate_usage( array &$total, array $usage ) {
        $total['prompt_tokens']     += (int) ( $usage['prompt_tokens']     ?? 0 );
        $total['completion_tokens'] += (int) ( $usage['completion_tokens'] ?? 0 );
        $total['total_tokens']      += (int) ( $usage['total_tokens']      ?? 0 );
    }

    /**
     * [УЛУЧШ 4] Очистка markdown-обёртки из JSON-ответа ИИ.
     *
     * Современные модели (особенно mini/nano) часто оборачивают JSON
     * в ```json ... ``` или ``` ... ```, что ломает json_decode().
     *
     * @param string $content  Сырой ответ от ИИ
     * @return string  Очищенная JSON-строка
     */
    private static function strip_markdown_json( $content ) {
        if ( empty( $content ) ) {
            return '';
        }

        $content = trim( $content );

        // Убираем ```json ... ``` и ``` ... ```
        $content = preg_replace( '/^```(?:json)?\s*/i', '', $content );
        $content = preg_replace( '/\s*```$/', '', $content );

        return trim( $content );
    }
}
