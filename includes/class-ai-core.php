<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AIPG_Core {

    /* ═══════════════════════════════════════════════════════════
       СТАРЫЙ ХЕНДЛЕР (простая генерация — оставляем для совместимости)
    ═══════════════════════════════════════════════════════════ */

    public static function handle_generate() {
        check_ajax_referer( 'aipg_generate_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $raw_data = isset( $_POST['raw_data'] ) ? sanitize_textarea_field( $_POST['raw_data'] ) : '';
        if ( empty( $raw_data ) ) {
            wp_send_json_error( [ 'message' => 'Введите данные для генерации.' ] );
        }

        $prompt = "Ты — профессиональный копирайтер. На основе следующих данных создай страницу для сайта.\n\n"
                . "Данные: {$raw_data}\n\n"
                . "Верни ответ строго в формате JSON (без markdown-обёртки, только чистый JSON):\n"
                . '{"title": "Заголовок страницы", "content": "<p>HTML-контент страницы...</p>"}';

        $result = ProTalkRouterService::ask( $prompt );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        $ai_data = json_decode( $result['content'], true );
        if ( empty( $ai_data['title'] ) || empty( $ai_data['content'] ) ) {
            $ai_data = [
                'title'   => 'Страница от ' . date( 'd.m.Y H:i' ),
                'content' => wp_kses_post( $result['content'] ),
            ];
        }

        $post_id = self::create_wp_page( $ai_data['title'], $ai_data['content'] );
        if ( is_wp_error( $post_id ) || ! $post_id ) {
            wp_send_json_error( [ 'message' => 'Ошибка при создании страницы в WordPress.' ] );
        }

        // [УЛУЧШ 2] Серверное отслеживание токенов через таблицу логов
        $raw_request  = wp_json_encode( [ 'prompt' => $prompt, 'model' => $result['model'] ?? '' ], JSON_UNESCAPED_UNICODE );
        $raw_response = wp_json_encode( $result, JSON_UNESCAPED_UNICODE );
        $log_id = AIPG_AgentLogger::start( 'generate', $result['model'] ?? '', $raw_data );
        AIPG_AgentLogger::finish_success( $log_id, 'Страница создана: ' . $ai_data['title'], (int) ( $result['usage']['total_tokens'] ?? 0 ), 0, $raw_request, $raw_response );

        wp_send_json_success( [
            'message' => 'Страница успешно создана!',
            'url'     => get_permalink( $post_id ),
            'usage'   => $result['usage'],
            'model'   => $result['model'],
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ШАГ 1: АНАЛИЗ → ПЛАН (фоновое выполнение)
    ═══════════════════════════════════════════════════════════ */

    /**
     * Принимает raw_data + файлы, извлекает текст, создаёт фоновую задачу анализа.
     * Возвращает task_id для поллинга.
     *
     * [БАГ 2 ИСПРАВЛЕН] Извлекает текст из файлов (PDF, DOCX, TXT) на стороне PHP
     * и передаёт его ИИ вместо URL.
     *
     * [БАГ 3 ИСПРАВЛЕН] Анализ выполняется в фоновой задаче (non-blocking HTTP),
     * а не синхронно — защита от таймаута PHP.
     */
    public static function handle_agent_analyze() {
        check_ajax_referer( 'aipg_agent_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $raw_data = isset( $_POST['raw_data'] ) ? sanitize_textarea_field( $_POST['raw_data'] ) : '';

        // ��бработка загруженных файлов с серверной валидацией
        $uploaded_files_info = [];
        if ( ! empty( $_FILES['ptaicb_files']['name'][0] ) ) {
            require_once( ABSPATH . 'wp-admin/includes/file.php' );
            require_once( ABSPATH . 'wp-admin/includes/media.php' );
            require_once( ABSPATH . 'wp-admin/includes/image.php' );

            $files = $_FILES['ptaicb_files'];
            $upload_errors = [];

            foreach ( $files['name'] as $key => $value ) {
                if ( $files['name'][$key] ) {
                    $file = [
                        'name'     => $files['name'][$key],
                        'type'     => $files['type'][$key],
                        'tmp_name' => $files['tmp_name'][$key],
                        'error'    => $files['error'][$key],
                        'size'     => $files['size'][$key]
                    ];

                    // Серверная валидация файла
                    $validation = AIPG_FileValidator::validate( $file );
                    if ( is_wp_error( $validation ) ) {
                        $upload_errors[] = $validation->get_error_message();
                        continue;
                    }

                    $attachment_id = media_handle_sideload( $file, 0 );

                    if ( is_wp_error( $attachment_id ) ) {
                        $upload_errors[] = 'Ошибка загрузки: ' . $file['name'] . ' — ' . $attachment_id->get_error_message();
                        continue;
                    }

                    $url = wp_get_attachment_url( $attachment_id );
                    $extension = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );

                    // [БАГ 2] Извлекаем текст из файла на стороне PHP
                    $is_image = in_array( $extension, [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico' ], true );

                    if ( $is_image ) {
                        // Изображения — передаём URL (для Vision-моделей)
                        $uploaded_files_info[] = "- Изображение: {$file['name']} (URL: {$url}, ID: {$attachment_id})";
                    } else {
                        // Документы — извлекаем текст и передаём его ИИ
                        $attachment_path = get_attached_file( $attachment_id );
                        $extracted_text = AIPG_FileTextExtractor::extract( $attachment_path, $file['name'] );

                        if ( is_wp_error( $extracted_text ) ) {
                            $upload_errors[] = 'Ошибка извлечения текста: ' . $file['name'] . ' — ' . $extracted_text->get_error_message();
                            // Файл загружен, но текст не извлечён — передаём URL как фоллбэк
                            $uploaded_files_info[] = "- Файл: {$file['name']} (URL: {$url}, ID: {$attachment_id}) [не удалось извлечь текст]";
                        } elseif ( ! empty( $extracted_text ) ) {
                            $uploaded_files_info[] = "--- Файл: {$file['name']} (ID: {$attachment_id}) ---\n{$extracted_text}\n--- Конец файла ---";
                        } else {
                            $uploaded_files_info[] = "- Файл: {$file['name']} (URL: {$url}, ID: {$attachment_id}) [пустой файл]";
                        }
                    }
                }
            }

            // Если были ошибки загрузки — добавляем в ответ
            if ( ! empty( $upload_errors ) ) {
                $raw_data .= "\n\n[Ошибки загрузки файлов: " . implode( '; ', $upload_errors ) . "]";
            }
        }

        if ( ! empty( $uploaded_files_info ) ) {
            $raw_data .= "\n\nПрикрепленные файлы:\n" . implode( "\n", $uploaded_files_info );
        }

        if ( empty( $raw_data ) ) {
            wp_send_json_error( [ 'message' => 'Введите данные для анализа или прикрепите фай��ы.' ] );
        }

        // [БАГ 3] Создаём фоновую задачу для анализа (вместо синхронного вызова)
        $task_id = AIPG_BackgroundRunner::create_analyze_task( $raw_data );

        // Сохраняем task_id и raw_data в сессии
        AIPG_SessionStore::save( [
            'phase'    => 1,
            'raw_data' => $raw_data,
            'plan'     => null,
            'summary'  => null,
            'drafts'   => [],
            'task_id'  => $task_id,
        ] );

        wp_send_json_success( [
            'task_id' => $task_id,
            'message' => 'Задача анализа поставлена в очередь.',
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ШАГ 2: ВЫПОЛНЕНИЕ ПЛАНА → ЧЕРНОВИКИ (фоновое)
    ═══════════════════════════════════════════════════════════ */

    /**
     * Создаёт фоновую задачу для выполнения плана.
     * Возвращает task_id для поллинга.
     */
    public static function handle_agent_execute() {
        check_ajax_referer( 'aipg_agent_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $raw_data = isset( $_POST['raw_data'] ) ? sanitize_textarea_field( $_POST['raw_data'] ) : '';
        $plan_raw = isset( $_POST['plan'] )     ? wp_unslash( $_POST['plan'] )                  : '';
        $summary  = isset( $_POST['summary'] )  ? sanitize_text_field( $_POST['summary'] )       : '';

        $plan = json_decode( $plan_raw, true );

        if ( empty( $raw_data ) || empty( $plan ) ) {
            wp_send_json_error( [ 'message' => 'Не переданы raw_data или plan.' ] );
        }

        // Создаём фоновую задачу
        $task_id = AIPG_BackgroundRunner::create_execute_task( $raw_data, $plan, $summary );

        // Сохраняем task_id в сессии
        AIPG_SessionStore::save_task_id( $task_id );

        wp_send_json_success( [
            'task_id' => $task_id,
            'message' => 'Задача поставлена в очередь выполнения.',
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       ПОЛЛИНГ СТАТУСА ФОНОВОЙ ЗАДАЧИ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Возвращает текущий статус фоновой задачи.
     */
    public static function handle_task_status() {
        check_ajax_referer( 'aipg_agent_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $task_id = isset( $_POST['task_id'] ) ? sanitize_text_field( $_POST['task_id'] ) : '';

        if ( empty( $task_id ) ) {
            wp_send_json_error( [ 'message' => 'Не передан task_id.' ] );
        }

        $status = AIPG_BackgroundRunner::get_task_status( $task_id );

        if ( ! $status ) {
            wp_send_json_error( [ 'message' => 'Задача не найдена или истёк срок действия.' ] );
        }

        // Если задача завершена — обновляем сессию и токены
        if ( $status['status'] === 'completed' && ! empty( $status['result'] ) ) {
            if ( $status['type'] === 'analyze' ) {
                // Анализ завершён — сохраняем план в сессию
                $plan    = $status['result']['plan'] ?? [];
                $summary = $status['result']['summary'] ?? '';
                $session = AIPG_SessionStore::get();
                AIPG_SessionStore::save_analysis( $session['raw_data'] ?? '', $plan, $summary );
            } else {
                // Выполнение завершён — сохраняем черновики
                $drafts = $status['result']['drafts'] ?? [];
                AIPG_SessionStore::save_execution( $drafts );
            }

            // [УЛУЧШ 2] Серверное отслеживание токенов через таблицу логов
            $usage = $status['result']['usage'] ?? [];
            $result_json = wp_json_encode( $status['result'], JSON_UNESCAPED_UNICODE );

            // Формируем input_summary из данных фоновой задачи
            $task_full = AIPG_BackgroundRunner::get_task( $task_id );
            $input_summary = '';
            if ( $task_full ) {
                $input_summary = mb_substr( $task_full['raw_data'] ?? '', 0, 1000 );
                if ( ! empty( $task_full['plan'] ) ) {
                    $input_summary .= "\n\nПлан: " . wp_json_encode( $task_full['plan'], JSON_UNESCAPED_UNICODE );
                }
            }

            $log_id = AIPG_AgentLogger::start( $status['type'], ProTalkRouterService::get_current_model(), $input_summary );
            AIPG_AgentLogger::finish_success( $log_id, 'Фоновая задача завершена', (int) ( $usage['total_tokens'] ?? 0 ), 0, $input_summary, $result_json );
        }

        wp_send_json_success( $status );
    }

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ШАГ 3: ПУБЛИКАЦИЯ ЧЕРНОВИКОВ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Принимает массив post_id черновиков, публикует их.
     * Вызывается только после явного подтверждения пользователя.
     */
    public static function handle_agent_publish() {
        check_ajax_referer( 'aipg_agent_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $ids_raw = isset( $_POST['post_ids'] ) ? wp_unslash( $_POST['post_ids'] ) : '';
        $post_ids = json_decode( $ids_raw, true );

        if ( empty( $post_ids ) || ! is_array( $post_ids ) ) {
            wp_send_json_error( [ 'message' => 'Не переданы ID страниц для публикации.' ] );
        }

        $published = [];
        $errors    = [];

        foreach ( $post_ids as $post_id ) {
            $post_id = (int) $post_id;
            $res = AIPG_AgentTools::publish_page( $post_id );

            if ( ! empty( $res['success'] ) ) {
                $published[] = [
                    'post_id' => $post_id,
                    'url'     => $res['url'],
                    'title'   => get_the_title( $post_id ),
                ];
            } else {
                $errors[] = [
                    'post_id' => $post_id,
                    'error'   => $res['error'] ?? 'Неизвестная ошибка',
                ];
            }
        }

        // Очищаем сессию после публикации
        AIPG_SessionStore::clear();

        wp_send_json_success( [
            'published' => $published,
            'errors'    => $errors,
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       НАСТРОЙКИ И МОДЕЛЬ
       Хранение: wp_options (стандартный WordPress API).
       Ключи: ptaicb_bot_id, ptaicb_bot_token, ptaicb_user_email.
    ═══════════════════════════════════════════════════════════ */

    /**
     * Прочитать настройки из wp_options.
     *
     * @return array [ 'bot_id' => '', 'bot_token' => '', 'user_email' => '' ]
     */
    public static function read_settings() {
        return [
            'bot_id'     => (string) get_option( 'ptaicb_bot_id',     '' ),
            'bot_token'  => (string) get_option( 'ptaicb_bot_token',  '' ),
            'user_email' => (string) get_option( 'ptaicb_user_email', '' ),
        ];
    }

    /**
     * Сохранить настройки в wp_options.
     *
     * @param string $bot_id
     * @param string $bot_token
     * @param string $user_email
     */
    private static function write_settings( $bot_id, $bot_token, $user_email ) {
        update_option( 'ptaicb_bot_id',     $bot_id,     false );
        update_option( 'ptaicb_bot_token',  $bot_token,  false );
        update_option( 'ptaicb_user_email', $user_email, false );
    }

    /**
     * AJAX: вернуть текущие настройки клиенту.
     */
    public static function handle_get_settings() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $s = self::read_settings();

        wp_send_json_success( [
            'bot_id'     => $s['bot_id'],
            'bot_token'  => $s['bot_token'],
            'user_email' => $s['user_email'],
        ] );
    }

    /**
     * AJAX: сохранить настройки в wp_options.
     */
    public static function handle_save_settings() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $bot_id     = sanitize_text_field( wp_unslash( $_POST['bot_id']     ?? '' ) );
        $bot_token  = sanitize_text_field( wp_unslash( $_POST['bot_token']  ?? '' ) );
        $user_email = sanitize_email(      wp_unslash( $_POST['user_email'] ?? '' ) );

        self::write_settings( $bot_id, $bot_token, $user_email );

        wp_send_json_success( [
            'message' => 'Настройки сохранены.',
            'saved'   => [
                'bot_id'     => $bot_id,
                'bot_token'  => $bot_token,
                'user_email' => $user_email,
            ],
        ] );
    }

    public static function handle_save_model() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $model     = isset( $_POST['model'] ) ? sanitize_text_field( $_POST['model'] ) : '';
        $available = ProTalkRouterService::get_available_models();

        if ( ! array_key_exists( $model, $available ) ) {
            wp_send_json_error( [ 'message' => 'Неизвестная модель.' ] );
        }

        update_option( 'ptaicb_ai_model', $model );

        wp_send_json_success( [
            'message' => 'Модель сохранена.',
            'model'   => $model,
            'label'   => $available[ $model ],
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       УПРАВЛЕНИЕ ТОКЕНАМИ И СЕССИЕЙ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Сбросить серверный счётчик токенов.
     */
    public static function handle_reset_tokens() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        AIPG_AgentLogger::reset_tokens();

        wp_send_json_success( [
            'message' => 'Счётчик токенов сброшен.',
            'total'   => 0,
        ] );
    }

    /**
     * ��чистить текущую сессию.
     */
    public static function handle_clear_session() {
        check_ajax_referer( 'aipg_agent_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        AIPG_SessionStore::clear();

        wp_send_json_success( [ 'message' => 'Сессия очищена.' ] );
    }

    /* ═══════════════════════════════════════════════════════════
       ОТЛАДКА — AJAX-ХЕНДЛЕРЫ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Тест 1: Проверка подключения к БД через AJAX.
     * Выполняет SELECT 1 и возвращает время ответа.
     */
    public static function handle_debug_db_status() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        global $wpdb;

        $start = microtime( true );
        $result = $wpdb->query( 'SELECT 1' );
        $time = round( ( microtime( true ) - $start ) * 1000, 2 );

        if ( $result === false ) {
            wp_send_json_error( [
                'message' => 'Ошибка выполнения запроса SELECT 1.',
                'error'   => $wpdb->last_error,
            ] );
        }

        $db_version = $wpdb->get_var( 'SELECT VERSION()' );

        wp_send_json_success( [
            'message'     => 'Подключение к БД работает корректно.',
            'query_time'  => $time . ' мс',
            'db_version'  => $db_version,
            'db_host'     => DB_HOST,
            'db_name'     => DB_NAME,
            'db_user'     => DB_USER,
            'db_prefix'   => $wpdb->prefix,
        ] );
    }

    /**
     * Тест 2: Чтение опций плагина через AJAX.
     */
    public static function handle_debug_read_options() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $options = [
            'ptaicb_bot_id'     => get_option( 'ptaicb_bot_id',     '' ),
            'ptaicb_bot_token'  => get_option( 'ptaicb_bot_token',  '' ),
            'ptaicb_user_email' => get_option( 'ptaicb_user_email', '' ),
            'ptaicb_ai_model'   => get_option( 'ptaicb_ai_model',   '' ),
        ];

        // Маскируем токен для безопасности
        $token_preview = $options['ptaicb_bot_token'];
        if ( strlen( $token_preview ) > 12 ) {
            $token_preview = substr( $token_preview, 0, 8 ) . '...' . substr( $token_preview, -4 );
        } elseif ( ! empty( $token_preview ) ) {
            $token_preview = '***';
        }

        wp_send_json_success( [
            'message' => 'Настройки успешно прочитаны из wp_options.',
            'options' => [
                'ptaicb_bot_id'     => [
                    'value'   => $options['ptaicb_bot_id'],
                    'length'  => strlen( $options['ptaicb_bot_id'] ),
                    'empty'   => empty( $options['ptaicb_bot_id'] ),
                ],
                'ptaicb_bot_token'  => [
                    'value'   => $token_preview,
                    'length'  => strlen( $options['ptaicb_bot_token'] ),
                    'empty'   => empty( $options['ptaicb_bot_token'] ),
                ],
                'ptaicb_user_email' => [
                    'value'   => $options['ptaicb_user_email'],
                    'length'  => strlen( $options['ptaicb_user_email'] ),
                    'empty'   => empty( $options['ptaicb_user_email'] ),
                ],
                'ptaicb_ai_model'   => [
                    'value'   => $options['ptaicb_ai_model'],
                    'length'  => strlen( $options['ptaicb_ai_model'] ),
                    'empty'   => empty( $options['ptaicb_ai_model'] ),
                ],
            ],
        ] );
    }

    /**
     * Тест 3: Запись и чтение тестовой опции.
     */
    public static function handle_debug_write_options() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        $test_value = 'ptaicb_test_' . time() . '_' . wp_generate_password( 8, false );
        $test_key   = 'ptaicb_debug_test';

        // Записываем
        $start = microtime( true );
        $write_result = update_option( $test_key, $test_value, false );
        $write_time = round( ( microtime( true ) - $start ) * 1000, 2 );

        if ( ! $write_result ) {
            wp_send_json_error( [
                'message' => 'update_option() вернул false. Запись не удалась.',
                'key'     => $test_key,
                'value'   => $test_value,
            ] );
        }

        // Читаем обратно
        $start = microtime( true );
        $read_value = get_option( $test_key, '' );
        $read_time = round( ( microtime( true ) - $start ) * 1000, 2 );

        // Удаляем тестовую опцию
        delete_option( $test_key );

        $match = ( $read_value === $test_value );

        wp_send_json_success( [
            'message'     => $match ? 'Запись и чтение работают корректно.' : 'Значение после чтения не совпадает с записанным!',
            'written'     => $test_value,
            'read_back'   => $read_value,
            'match'       => $match,
            'write_time'  => $write_time . ' мс',
            'read_time'   => $read_time . ' мс',
        ] );
    }

    /**
     * Тест 4: Прямой SQL-запрос к wp_options.
     */
    public static function handle_debug_raw_sql() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        global $wpdb;

        $table   = $wpdb->options;
        $keys    = [ 'ptaicb_bot_id', 'ptaicb_bot_token', 'ptaicb_user_email', 'ptaicb_ai_model' ];
        $keys_in = implode( ',', array_map( function ( $k ) use ( $wpdb ) { return $wpdb->prepare( '%s', $k ); }, $keys ) );

        $start = microtime( true );
        $rows  = $wpdb->get_results(
            "SELECT option_name, option_value, LENGTH(option_value) AS val_length, autoload
             FROM {$table}
             WHERE option_name IN ({$keys_in})
             ORDER BY option_name"
        );
        $time  = round( ( microtime( true ) - $start ) * 1000, 2 );

        if ( $wpdb->last_error ) {
            wp_send_json_error( [
                'message' => 'Ошибка SQL-запроса.',
                'error'   => $wpdb->last_error,
            ] );
        }

        $result = [];
        foreach ( $rows as $row ) {
            $val = $row->option_value;
            // Маскируем токен
            if ( $row->option_name === 'ptaicb_bot_token' && strlen( $val ) > 12 ) {
                $val = substr( $val, 0, 8 ) . '...' . substr( $val, -4 );
            }
            $result[] = [
                'option_name'  => $row->option_name,
                'option_value' => $val,
                'length'       => (int) $row->val_length,
                'autoload'     => $row->autoload,
            ];
        }

        wp_send_json_success( [
            'message'    => 'SQL-запрос выполнен успешно.',
            'query_time' => $time . ' мс',
            'rows'       => $result,
            'table'      => $table,
        ] );
    }

    /**
     * Тест 5: Проверка AJAX-маршрута.
     */
    public static function handle_debug_ajax_route() {
        check_ajax_referer( 'aipg_settings_nonce', 'security' );
        if ( ! aipg_current_user_can() ) {
            wp_send_json_error( [ 'message' => 'Недостаточно прав.' ] );
        }

        wp_send_json_success( [
            'message'       => 'AJAX-маршрут работает корректно.',
            'timestamp'     => current_time( 'mysql' ),
            'php_version'   => PHP_VERSION,
            'wp_version'    => get_bloginfo( 'version' ),
            'plugin_path'   => AIPG_PLUGIN_PATH,
            'plugin_url'    => AIPG_PLUGIN_URL,
            'current_user'  => wp_get_current_user()->user_login,
            'can_manage'    => current_user_can( 'ptaicb_manage_ai' ),
            'memory_usage'  => size_format( memory_get_usage( true ) ),
        ] );
    }

    /* ═══════════════════════════════════════════════════════════
       ВСПОМОГАТЕЛЬНЫЕ МЕТОДЫ
    ═══════════════════════════════════════════════════════════ */

    private static function create_wp_page( $title, $content ) {
        return wp_insert_post( [
            'post_title'   => wp_strip_all_tags( $title ),
            'post_content' => wp_kses_post( $content ),
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_author'  => get_current_user_id(),
        ] );
    }
}