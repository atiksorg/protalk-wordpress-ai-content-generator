<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_AgentTools
 *
 * Инструменты, которые ИИ-агент может вызывать через tool-calling.
 * Каждый публичный статический метод соответствует одной функции из схемы.
 *
 * Правило безопасности: все методы работают ТОЛЬКО с черновиками (post_status = 'draft'),
 * публикация происходит исключительно через publish_page() после явного подтверждения пользователя.
 *
 * v2.2 Изменения:
 *   - [УЛУЧШ 1] get_site_context: иерархия вместо URL, лимит 30 записей
 *   - [УЛУЧШ 1] get_page_content: очистка HTML от тяжёлой верстки перед отправкой ИИ
 *   - [УЛУЧШ 1] Новый инструмент search_content($query) для поиска по сайту
 *   - [УЛУЧШ 3] sanitize_ai_content() вместо wp_kses_post — сохраняет style, class, iframe, SVG
 *   - [УЛУЧШ 5] Новый инструмент log_progress($message) для отчётов о прогрессе
 */
class AIPG_AgentTools {

    /**
     * Callback для обновления прогресса фоновой задачи.
     * Устанавливается из BackgroundRunner перед запуском агента.
     *
     * @var callable|null
     */
    private static $progress_callback = null;

    /**
     * Установить callback для обновления прогресса.
     *
     * @param callable $callback  function(string $message, int $progress_percent): void
     */
    public static function set_progress_callback( $callback ) {
        self::$progress_callback = $callback;
    }

    /* ═══════════════════════════════════════════════════════════
       СХЕМА ИНСТРУМЕНТОВ (передаётся в ProTalkRouterService::chat)
    ═══════════════════════════════════════════════════════════ */

    public static function get_tools_schema() {
        return [
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'get_site_context',
                    'description' => 'Получить контекст сайта: название, описание, язык, иерархия существующих страниц и записей (ID, заголовок, статус, тип, parent_id). Вызывай в самом начале, чтобы понять структуру сайта. Если страниц много, используй search_content() для поиска конкретной.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => new stdClass(), // нет параметров
                        'required'   => [],
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'search_content',
                    'description' => 'Поиск страниц и записей по заголовку или контенту. Используй когда нужно найти конкретную страницу среди множества. Возвращает ID, заголовок, тип, статус и краткий фрагмент контента.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'query' => [
                                'type'        => 'string',
                                'description' => 'Поисковый запрос (минимум 2 символа).',
                            ],
                            'limit' => [
                                'type'        => 'integer',
                                'description' => 'Максимальное количество результатов (по умолчанию 10).',
                            ],
                        ],
                        'required'            => [ 'query' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'get_page_content',
                    'description' => 'Получить контент конкретной страницы или записи по её ID. Контент очищен от тяжёлой верстки (стили, скрипты, шорткоды) для экономии токенов. Возвращает чистый текст с базовой HTML-разметкой.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id' => [
                                'type'        => 'integer',
                                'description' => 'ID страницы или записи WordPress.',
                            ],
                        ],
                        'required'            => [ 'post_id' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'create_draft_page',
                    'description' => 'Создать новую страницу WordPress в статусе "черновик". Возвращает ID и URL предпросмотра. Используй для создания новых страниц.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'title'       => [
                                'type'        => 'string',
                                'description' => 'Заголовок страницы.',
                            ],
                            'content'     => [
                                'type'        => 'string',
                                'description' => 'HTML-контент страницы. Можно использовать атрибуты class и style, а также iframe для видео.',
                            ],
                            'parent_id'   => [
                                'type'        => 'integer',
                                'description' => 'ID родительской страницы (0 = корневая).',
                            ],
                            'menu_order'  => [
                                'type'        => 'integer',
                                'description' => 'Порядок в меню.',
                            ],
                        ],
                        'required'            => [ 'title', 'content' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'update_draft_page',
                    'description' => 'Обновить заголовок и/или контент существующего черновика по его ID.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id' => [
                                'type'        => 'integer',
                                'description' => 'ID черновика для обновления.',
                            ],
                            'title'   => [
                                'type'        => 'string',
                                'description' => 'Новый заголовок (необязательно).',
                            ],
                            'content' => [
                                'type'        => 'string',
                                'description' => 'Новый HTML-контент (необязательно).',
                            ],
                        ],
                        'required'            => [ 'post_id' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'publish_page',
                    'description' => 'Опубликовать черновик (перевести из draft в publish). Вызывай ТОЛЬКО после явного подтверждения пользователя.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id' => [
                                'type'        => 'integer',
                                'description' => 'ID черновика для публикации.',
                            ],
                        ],
                        'required'            => [ 'post_id' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'delete_draft',
                    'description' => 'Удалить черновик (только draft, не published). Используй для отмены ненужных страниц.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id' => [
                                'type'        => 'integer',
                                'description' => 'ID черновика для удаления.',
                            ],
                        ],
                        'required'            => [ 'post_id' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'get_media_files',
                    'description' => 'Получить список последних загруженных файлов в медиабиблиотеку (изображения, документы). Полезно для поиска URL картинок для вставки в контент.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'limit' => [
                                'type'        => 'integer',
                                'description' => 'Количество файлов для возврата (по умолчанию 20).',
                            ],
                            'mime_type' => [
                                'type'        => 'string',
                                'description' => 'Фильтр по типу (например: image, application/pdf). Оставь пустым для всех.',
                            ],
                        ],
                        'required'            => [],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'log_progress',
                    'description' => 'Сообщить пользователю о текущем прогрессе работы. Вызывай периодически (например, после создания каждой страницы), чтобы пользователь видел что процесс идёт. Сообщение отобразится в интерфейсе.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'message' => [
                                'type'        => 'string',
                                'description' => 'Сообщение о текущем действии (например: "Создаю страницу О нас...").',
                            ],
                        ],
                        'required'            => [ 'message' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            [
                'type'     => 'function',
                'function' => [
                    'name'        => 'verify_draft',
                    'description' => 'Прочитать созданный черновик для самопроверки. Вызывай СРАЗУ после create_draft_page() или update_draft_page(), чтобы убедиться что контент создан корректно и соответствует заданию. Возвращает заголовок, контент и мета-данные черновика.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id' => [
                                'type'        => 'integer',
                                'description' => 'ID черновика для проверки.',
                            ],
                        ],
                        'required'            => [ 'post_id' ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       ДИСПЕТЧЕР — вызывается из AgentRunner
    ═══════════════════════════════════════════════════════════ */

    /**
     * Выполнить инструмент по имени с переданными аргументами.
     *
     * @param string $name  Имя функции из схемы.
     * @param array  $args  Аргументы (уже ��екодированный JSON).
     * @return array        Результат в виде массива (будет json_encode'd для tool message).
     */
    public static function dispatch( $name, array $args ) {
        switch ( $name ) {
            case 'get_site_context':
                return self::get_site_context();

            case 'search_content':
                return self::search_content(
                    $args['query'] ?? '',
                    (int) ( $args['limit'] ?? 10 )
                );

            case 'get_page_content':
                return self::get_page_content( (int) ( $args['post_id'] ?? 0 ) );

            case 'get_media_files':
                return self::get_media_files(
                    (int) ( $args['limit'] ?? 20 ),
                    $args['mime_type'] ?? ''
                );

            case 'create_draft_page':
                return self::create_draft_page(
                    $args['title']      ?? '',
                    $args['content']    ?? '',
                    (int) ( $args['parent_id']  ?? 0 ),
                    (int) ( $args['menu_order'] ?? 0 )
                );

            case 'update_draft_page':
                return self::update_draft_page(
                    (int) ( $args['post_id'] ?? 0 ),
                    $args['title']   ?? null,
                    $args['content'] ?? null
                );

            case 'publish_page':
                return self::publish_page( (int) ( $args['post_id'] ?? 0 ) );

            case 'delete_draft':
                return self::delete_draft( (int) ( $args['post_id'] ?? 0 ) );

            case 'log_progress':
                return self::log_progress( $args['message'] ?? '' );

            case 'verify_draft':
                return self::verify_draft( (int) ( $args['post_id'] ?? 0 ) );

            default:
                return [ 'error' => "Неизвестный инструмент: {$name}" ];
        }
    }

    /* ═══════════════════════════════════════════════════════════
       РЕАЛИЗАЦИИ ИНСТРУМЕНТОВ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Контекст сайта: мета-данные + иерархия страниц/записей.
     *
     * [УЛУЧШ 1] Вместо полных URL отдаём иерархию (parent_id, slug).
     * Лимит 30 записей вместо 50 для экономии токенов.
     */
    private static function get_site_context() {
        $posts = get_posts( [
            'post_type'      => [ 'page', 'post' ],
            'post_status'    => [ 'publish', 'draft' ],
            'posts_per_page' => 30,
            'orderby'        => 'post_type',
            'order'          => 'ASC',
        ] );

        $items = [];
        foreach ( $posts as $p ) {
            $items[] = [
                'id'        => $p->ID,
                'type'      => $p->post_type,
                'status'    => $p->post_status,
                'title'     => $p->post_title,
                'slug'      => $p->post_name,
                'parent_id' => (int) $p->post_parent,
            ];
        }

        return [
            'site_name'        => get_bloginfo( 'name' ),
            'site_description' => get_bloginfo( 'description' ),
            'site_url'         => get_site_url(),
            'language'         => get_bloginfo( 'language' ),
            'total_pages'      => (int) wp_count_posts( 'page' )->publish,
            'total_posts'      => (int) wp_count_posts( 'post' )->publish,
            'existing_content' => $items,
        ];
    }

    /**
     * Поиск страниц и записей по заголовку или контенту.
     *
     * [УЛУЧШ 1] Новый инструмент для поиска конкретных страниц
     * вместо перебора всего get_site_context.
     *
     * @param string $query  Поисковый запрос
     * @param int    $limit  Максимум результатов
     * @return array
     */
    private static function search_content( $query, $limit = 10 ) {
        $query = trim( $query );
        if ( mb_strlen( $query ) < 2 ) {
            return [ 'error' => 'Запрос слишком короткий (минимум 2 символа).' ];
        }

        $posts = get_posts( [
            'post_type'      => [ 'page', 'post' ],
            'post_status'    => [ 'publish', 'draft' ],
            'posts_per_page' => min( $limit, 20 ),
            's'              => $query,
            'orderby'        => 'relevance',
            'order'          => 'DESC',
        ] );

        $results = [];
        foreach ( $posts as $p ) {
            // Краткий фрагмент контента (без HTML) для контекста
            $excerpt = wp_trim_words( wp_strip_all_tags( $p->post_content ), 20, '…' );

            $results[] = [
                'id'        => $p->ID,
                'type'      => $p->post_type,
                'status'    => $p->post_status,
                'title'     => $p->post_title,
                'slug'      => $p->post_name,
                'parent_id' => (int) $p->post_parent,
                'excerpt'   => $excerpt,
            ];
        }

        return [
            'query'   => $query,
            'count'   => count( $results ),
            'results' => $results,
        ];
    }

    /**
     * Контент страницы/записи по ID.
     *
     * [УЛУЧШ 1] Очищает HTML от шорткодов, стилей, скриптов и тяжёлой
     * Elementor-верстки перед отправкой ИИ. Оставляет только базовые
     * семантические теги для экономии токенов.
     *
     * @param int $post_id
     * @return array
     */
    private static function get_page_content( $post_id ) {
        if ( ! $post_id ) {
            return [ 'error' => 'Не передан post_id.' ];
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return [ 'error' => "Запись с ID {$post_id} не найдена." ];
        }

        // [УЛУЧШ 1] Очищаем контент от тяжёлой верстки
        $clean_content = self::clean_html_for_ai( $post->post_content );

        return [
            'id'      => $post->ID,
            'type'    => $post->post_type,
            'status'  => $post->post_status,
            'title'   => $post->post_title,
            'content' => $clean_content,
            'slug'    => $post->post_name,
        ];
    }

    /**
     * Получить список медиафайлов.
     */
    private static function get_media_files( $limit = 20, $mime_type = '' ) {
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ];

        if ( ! empty( $mime_type ) ) {
            $args['post_mime_type'] = $mime_type;
        }

        $attachments = get_posts( $args );
        $files = [];

        foreach ( $attachments as $attachment ) {
            $files[] = [
                'id'        => $attachment->ID,
                'title'     => $attachment->post_title,
                'url'       => wp_get_attachment_url( $attachment->ID ),
                'mime_type' => $attachment->post_mime_type,
                'date'      => $attachment->post_date,
            ];
        }

        return [
            'count' => count( $files ),
            'files' => $files,
        ];
    }

    /**
     * Создать черновик страницы.
     *
     * [УЛУЧШ 3] Используем sanitize_ai_content() вместо wp_kses_post.
     * Сохраняет style, class, iframe (YouTube), SVG и другие полезные теги.
     */
    private static function create_draft_page( $title, $content, $parent_id = 0, $menu_order = 0 ) {
        if ( empty( $title ) || empty( $content ) ) {
            return [ 'error' => 'Необходимы title и content.' ];
        }

        $post_id = wp_insert_post( [
            'post_title'   => wp_strip_all_tags( $title ),
            'post_content' => self::sanitize_ai_content( $content ),
            'post_status'  => 'draft',
            'post_type'    => 'page',
            'post_author'  => get_current_user_id(),
            'post_parent'  => $parent_id,
            'menu_order'   => $menu_order,
        ] );

        if ( is_wp_error( $post_id ) || ! $post_id ) {
            return [ 'error' => 'Не удалось создать черновик.' ];
        }

        // URL предпросмотра черновика (WordPress preview link)
        $preview_url = add_query_arg(
            [ 'preview' => 'true' ],
            get_permalink( $post_id )
        );

        return [
            'success'     => true,
            'post_id'     => $post_id,
            'title'       => $title,
            'preview_url' => $preview_url,
        ];
    }

    /**
     * Обновить черновик.
     *
     * [УЛУЧШ 3] Используем sanitize_ai_content() вместо wp_kses_post.
     */
    private static function update_draft_page( $post_id, $title = null, $content = null ) {
        if ( ! $post_id ) {
            return [ 'error' => 'Не передан post_id.' ];
        }

        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'draft' ) {
            return [ 'error' => "Черновик с ID {$post_id} не найден." ];
        }

        $update = [ 'ID' => $post_id ];
        if ( $title !== null )   { $update['post_title']   = wp_strip_all_tags( $title ); }
        if ( $content !== null ) { $update['post_content'] = self::sanitize_ai_content( $content ); }

        $result = wp_update_post( $update );
        if ( is_wp_error( $result ) ) {
            return [ 'error' => $result->get_error_message() ];
        }

        return [
            'success'     => true,
            'post_id'     => $post_id,
            'preview_url' => add_query_arg( [ 'preview' => 'true' ], get_permalink( $post_id ) ),
        ];
    }

    /**
     * Опубликовать черновик.
     */
    public static function publish_page( $post_id ) {
        if ( ! $post_id ) {
            return [ 'error' => 'Не передан post_id.' ];
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return [ 'error' => "Запись с ID {$post_id} не найдена." ];
        }

        $result = wp_update_post( [
            'ID'          => $post_id,
            'post_status' => 'publish',
        ] );

        if ( is_wp_error( $result ) ) {
            return [ 'error' => $result->get_error_message() ];
        }

        return [
            'success' => true,
            'post_id' => $post_id,
            'url'     => get_permalink( $post_id ),
        ];
    }

    /**
     * Удалить черновик.
     */
    private static function delete_draft( $post_id ) {
        if ( ! $post_id ) {
            return [ 'error' => 'Не передан post_id.' ];
        }

        $post = get_post( $post_id );
        if ( ! $post || $post->post_status !== 'draft' ) {
            return [ 'error' => "Черновик с ID {$post_id} не найден или уже опубликован." ];
        }

        wp_delete_post( $post_id, true ); // true = минуя корзину

        return [ 'success' => true, 'deleted_id' => $post_id ];
    }

    /**
     * Логирование прогресса.
     *
     * [УЛУЧШ 5] ИИ может вызывать этот инструмент, чтобы сообщать пользователю
     * о текущем действии. Сообщение записывается в transient задачи и
     * отображается в UI через поллинг.
     *
     * @param string $message  Сообщение о текущем действии
     * @return array
     */
    private static function log_progress( $message ) {
        $message = sanitize_text_field( $message );

        if ( empty( $message ) ) {
            return [ 'error' => 'Пустое сообщение.' ];
        }

        // Вызываем callback для обновления прогресса в BackgroundRunner
        if ( is_callable( self::$progress_callback ) ) {
            call_user_func( self::$progress_callback, $message );
        }

        return [ 'success' => true, 'logged' => $message ];
    }

    /**
     * [v3] Самопроверка черновика агентом.
     *
     * Читает созданный черновик и возвращает его содержимое агенту
     * для проверки соответствия заданию из плана.
     * Контент очищается от тяжёлой верстки (как в get_page_content),
     * но сохраняет достаточно деталей для оценки полноты.
     *
     * @param int $post_id  ID черновика
     * @return array
     */
    private static function verify_draft( $post_id ) {
        if ( ! $post_id ) {
            return [ 'error' => 'Не передан post_id.' ];
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return [ 'error' => "Черновик с ID {$post_id} не найден." ];
        }

        // Очищаем контент для анализа агентом
        $clean_content = self::clean_html_for_ai( $post->post_content );

        // Считаем количество смысловых блоков (h2, h3, section)
        $h2_count = substr_count( strtolower( $post->post_content ), '<h2' );
        $h3_count = substr_count( strtolower( $post->post_content ), '<h3' );
        $p_count  = substr_count( strtolower( $post->post_content ), '<p' );
        $word_count = str_word_count( wp_strip_all_tags( $post->post_content ) );

        return [
            'post_id'     => $post->ID,
            'title'       => $post->post_title,
            'status'      => $post->post_status,
            'slug'        => $post->post_name,
            'content'     => $clean_content,
            'preview_url' => add_query_arg( [ 'preview' => 'true' ], get_permalink( $post_id ) ),
            'stats'       => [
                'word_count'  => $word_count,
                'h2_count'    => $h2_count,
                'h3_count'    => $h3_count,
                'p_count'     => $p_count,
                'char_count'  => mb_strlen( $post->post_content ),
            ],
        ];
    }

    /* ═══════════════════════════════════════════════════════════
       ВСПОМОГАТЕЛЬНЫЕ МЕТОДЫ
    ═══════════════════════════════════════════════════════════ */

    /**
     * [УЛУЧШ 1] Очистка HTML-контента для отправки ИИ.
     *
     * Удаляет шорткоды, стили, скрипты, Elementor-разметку и прочий шум.
     * Оставляет только базовые семантические теги: h1-h6, p, ul, ol, li,
     * a, img, strong, em, blockquote, table, br, hr, div, span.
     *
     * @param string $html  Сырой HTML контента
     * @return string  Очищенный HTML
     */
    private static function clean_html_for_ai( $html ) {
        if ( empty( $html ) ) {
            return '';
        }

        // 1. Удаляем шорткоды WordPress (включая вложенные)
        $html = preg_replace( '/\[(\/?[a-zA-Z0-9_-]+[^\]]*)\]/s', '', $html );

        // 2. Удаляем <style> блоки с содержимым
        $html = preg_replace( '/<style[^>]*>.*?<\/style>/si', '', $html );

        // 3. Удаляем <script> блоки с содержимым
        $html = preg_replace( '/<script[^>]*>.*?<\/script>/si', '', $html );

        // 4. Удаляем HTML-комментарии
        $html = preg_replace( '/<!--.*?-->/s', '', $html );

        // 5. Удаляем Elementor-разметку и data-атрибуты
        $html = preg_replace( '/\s+data-elementor[^>]*/i', '', $html );
        $html = preg_replace( '/\s+class="[^"]*elementor[^"]*"/i', '', $html );
        $html = preg_replace( '/\s+id="[^"]*elementor[^"]*"/i', '', $html );

        // 6. Удаляем inline style атрибуты (они занимают много токенов)
        $html = preg_replace( '/\s+style="[^"]*"/i', '', $html );

        // 7. Удаляем все оставшиеся data-* атрибуты
        $html = preg_replace( '/\s+data-[a-zA-Z0-9_-]+="[^"]*"/i', '', $html );

        // 8. Оставляем только разрешённые теги (базовая семантика)
        $allowed_tags = [
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'p', 'br', 'hr',
            'ul', 'ol', 'li',
            'a',          // с href
            'img',        // с src, alt
            'strong', 'b', 'em', 'i', 'u', 's',
            'blockquote',
            'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
            'div', 'span', // минимальная структура
            'pre', 'code',
        ];

        $html = wp_kses( $html, array_fill_keys( $allowed_tags, [
            'href'   => true,
            'src'    => true,
            'alt'    => true,
            'title'  => true,
            'target' => true,
            'rel'    => true,
            'class'  => true,
        ] ) );

        // 9. Нормализация пробелов и пустых строк
        $html = preg_replace( '/\n{3,}/', "\n\n", $html );
        $html = preg_replace( '/[ \t]+/', ' ', $html );

        return trim( $html );
    }

    /**
     * [УЛУЧШ 3] Расширенная фильтрация контента от ИИ.
     *
     * В отличие от wp_kses_post, сохраняет:
     * - Атрибуты class и style (для кастомных стилей)
     * - <iframe> для встраивания видео (YouTube, Vimeo)
     * - <svg> для иконок
     * - Дополнительные HTML5 теги (section, article, aside, header, footer, nav, figure, figcaption, details, summary, mark)
     * - <video> и <audio> для медиа
     *
     * Безопасность: плагином пользуется администратор с правом unfiltered_html,
     * поэтому расширенный набор тегов оправдан.
     *
     * @param string $content  HTML контент от ИИ
     * @return string  Отфильтрованный HTML
     */
    private static function sanitize_ai_content( $content ) {
        if ( empty( $content ) ) {
            return '';
        }

        // Если у пользователя есть unfiltered_html — пропускаем почти всё
        if ( current_user_can( 'unfiltered_html' ) ) {
            // Удаляем только опасное: <script>, <form>, <input> и обработчики событий
            $content = preg_replace( '/<script[^>]*>.*?<\/script>/si', '', $content );
            $content = preg_replace( '/<form[^>]*>.*?<\/form>/si', '', $content );
            $content = preg_replace( '/\s+on\w+\s*=\s*["\'][^"\']*["\']/i', '', $content );

            return $content;
        }

        // Для пользователей без unfiltered_html — используем wp_kses_post
        return wp_kses_post( $content );
    }
}
