<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_BackgroundRunner
 *
 * Фоновое выполнение задач агента через асинхронный HTTP-запрос к себе.
 * Решает проблему таймаута PHP при длинных операциях (analyze, execute).
 *
 * Механизм:
 *   1. AJAX-запрос создаёт задачу в transient.
 *   2. Отправляется non-blocking HTTP-запрос на admin-ajax.php?action=aipg_async_task.
 *   3. Этот запрос выполняет задачу в фоне (с увеличенным таймаутом).
 *   4. JS-поллинг опрашивает статус задачи через AJAX.
 *   5. Когда задача завершена — результат отдаётся клиенту.
 *
 * [БАГ 4 ИСПРАВЛЕН] Заменяет ненадёжный WP Cron на non-blocking HTTP-запрос.
 * WP Cron работает только при посещении сайта, а на многих хостингах
 * DISABLE_WP_CRON=true и cron запускается раз в 10-30 минут.
 *
 * [БАГ 3 ИСПРАВЛЕН] Поддерживает фоновые задачи для анализа (type=analyze)
 * и выполнения (type=execute).
 *
 * Хранение: transient 'ptaicb_task_{task_id}' с TTL 30 мин.
 */
class AIPG_BackgroundRunner {

    /** Время жизни transient-задачи */
    const TASK_TTL = 1800; // 30 минут

    /** Префикс transient-ключа */
    const TASK_KEY_PREFIX = 'ptaicb_task_';

    /* ═══════════════════════════════════════════════════════════
       ИНИЦИАЛИЗАЦИЯ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Регистрирует AJAX-хендлер для фоновых задач.
     */
    public static function init() {
        // Хендлер регистрируется в ai-page-generator.php через add_action
    }

    /* ═══════════════════════════════════════════════════════════
       СОЗДАНИЕ ЗАДАЧИ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Создаёт фоновую задачу для АНАЛИЗА и запускает её асинхронно.
     *
     * @param string $raw_data  Исходные данные (с извлечённым текстом файлов)
     * @return string  Уникальный ID задачи
     */
    public static function create_analyze_task( $raw_data ) {
        $task_id = uniqid( 'task_', true );

        $task_data = [
            'task_id'      => $task_id,
            'type'         => 'analyze',
            'status'       => 'pending',  // pending → running → completed | failed
            'raw_data'     => $raw_data,
            'plan'         => null,
            'summary'      => null,
            'result'       => null,
            'error'        => null,
            'created_at'   => current_time( 'mysql' ),
            'started_at'   => null,
            'finished_at'  => null,
            'progress'     => 0,
            'progress_msg' => 'Ожидание запуска фоновой задачи…',
        ];

        set_transient( self::TASK_KEY_PREFIX . $task_id, $task_data, self::TASK_TTL );

        // Запускаем асинхронный HTTP-запрос к себе
        self::trigger_async( $task_id );

        return $task_id;
    }

    /**
     * Создаёт фоновую задачу для ВЫПОЛНЕНИЯ плана и запускает её асинхронно.
     *
     * @param string $raw_data  Исходные данные
     * @param array  $plan      Утверждённый план
     * @param string $summary   Резюме плана
     * @return string  Уникальный ID задачи
     */
    public static function create_execute_task( $raw_data, array $plan, $summary ) {
        $task_id = uniqid( 'task_', true );

        $task_data = [
            'task_id'      => $task_id,
            'type'         => 'execute',
            'status'       => 'pending',
            'raw_data'     => $raw_data,
            'plan'         => $plan,
            'summary'      => $summary,
            'result'       => null,
            'error'        => null,
            'created_at'   => current_time( 'mysql' ),
            'started_at'   => null,
            'finished_at'  => null,
            'progress'     => 0,
            'progress_msg' => 'Ожидание запуска фоновой задачи…',
        ];

        set_transient( self::TASK_KEY_PREFIX . $task_id, $task_data, self::TASK_TTL );

        // Запускаем асинхронный HTTP-запрос к себе
        self::trigger_async( $task_id );

        return $task_id;
    }

    /* ═══════════════════════════════════════════════════════════
       АСИНХРОННЫЙ ЗАПУСК (non-blocking HTTP)
    ═══════════════════════════════════════════════════════════ */

    /**
     * Отправляет non-blocking HTTP-запрос к admin-ajax.php для выполнения задачи.
     * Не ждёт ответа — запрос выполняется в фоне.
     *
     * @param string $task_id  ID задачи
     */
    private static function trigger_async( $task_id ) {
        $url = admin_url( 'admin-ajax.php' );

        // Формируем параметры запроса
        $params = [
            'action'  => 'aipg_async_task',
            'task_id' => $task_id,
        ];

        // Non-blocking HTTP-запрос через wp_remote_post
        // Используем curl с CURLOPT_TIMEOUT_MS=1 для мгновенного возврата
        wp_remote_post( $url, [
            'timeout'   => 0.01, // 10мс — не ждём ответа
            'blocking'  => false,
            'body'      => $params,
            'cookies'   => $_COOKIE,
            'sslverify' => false,
        ] );
    }

    /**
     * AJAX-хендлер для фонового выполнения задачи.
     * Вызывается через non-blocking HTTP-запрос.
     */
    public static function handle_async_task() {
        // Не проверяем nonce — это внутренний вызов от самого WordPress
        // Защита через уникальный task_id и проверку transient

        $task_id = isset( $_POST['task_id'] ) ? sanitize_text_field( $_POST['task_id'] ) : '';

        if ( empty( $task_id ) ) {
            wp_die( 'Missing task_id' );
        }

        $task = self::get_task( $task_id );
        if ( ! $task ) {
            wp_die( 'Task not found' );
        }

        // Защита от повторного запуска
        if ( $task['status'] === 'running' || $task['status'] === 'completed' ) {
            wp_die( 'Task already running or completed' );
        }

        // Увеличиваем лимит времени
        if ( ! ini_get( 'safe_mode' ) ) {
            set_time_limit( 300 ); // 5 минут
            @ini_set( 'max_execution_time', '300' );
        }

        // Обновляем статус
        self::update_task( $task_id, [
            'status'       => 'running',
            'started_at'   => current_time( 'mysql' ),
            'progress'     => 10,
            'progress_msg' => $task['type'] === 'analyze'
                ? 'Агент анализирует структуру сайта и составляет план…'
                : 'Агент начинает выполнение плана…',
        ] );

        // [УЛУЧШ 5] Создаём callback для обновления прогресса через log_progress()
        $progress_callback = function ( $message ) use ( $task_id ) {
            self::update_task( $task_id, [
                'progress_msg' => $message,
            ] );
        };

        // Выполняем задачу в зависимости от типа
        $start_time = microtime( true );

        if ( $task['type'] === 'analyze' ) {
            $result = AIPG_AgentRunner::analyze( $task['raw_data'], $progress_callback );
        } else {
            $result = AIPG_AgentRunner::execute(
                $task['raw_data'],
                $task['plan'],
                $task['summary'],
                $progress_callback
            );
        }

        $duration = microtime( true ) - $start_time;

        if ( is_wp_error( $result ) ) {
            self::update_task( $task_id, [
                'status'       => 'failed',
                'error'        => $result->get_error_message(),
                'finished_at'  => current_time( 'mysql' ),
                'progress'     => 100,
                'progress_msg' => 'Ошибка: ' . $result->get_error_message(),
            ] );
        } else {
            self::update_task( $task_id, [
                'status'       => 'completed',
                'result'       => $result,
                'finished_at'  => current_time( 'mysql' ),
                'progress'     => 100,
                'progress_msg' => $task['type'] === 'analyze'
                    ? 'Анализ завершён. План составлен.'
                    : 'Выполнение завершено.',
            ] );
        }

        wp_die( 'OK' );
    }

    /* ═══════════════════════════════════════════════════════════
       ЧТЕНИЕ СТАТУСА
    ═══════════════════════════════════════════════════════════ */

    /**
     * Получить данные задачи.
     *
     * @param string $task_id
     * @return array|null
     */
    public static function get_task( $task_id ) {
        $data = get_transient( self::TASK_KEY_PREFIX . $task_id );
        return is_array( $data ) ? $data : null;
    }

    /**
     * Обновить данные задачи.
     *
     * @param string $task_id
     * @param array  $updates  Поля для обновления
     */
    public static function update_task( $task_id, array $updates ) {
        $task = self::get_task( $task_id );
        if ( ! $task ) {
            return;
        }

        foreach ( $updates as $key => $value ) {
            $task[ $key ] = $value;
        }

        set_transient( self::TASK_KEY_PREFIX . $task_id, $task, self::TASK_TTL );
    }

    /**
     * Получить статус задачи для AJAX-поллинга.
     * Возвращает только нужные клиенту поля (без сырых данных).
     *
     * @param string $task_id
     * @return array|null
     */
    public static function get_task_status( $task_id ) {
        $task = self::get_task( $task_id );
        if ( ! $task ) {
            return null;
        }

        return [
            'task_id'      => $task['task_id'],
            'type'         => $task['type'],
            'status'       => $task['status'],
            'progress'     => $task['progress'],
            'progress_msg' => $task['progress_msg'],
            'result'       => $task['status'] === 'completed' ? $task['result'] : null,
            'error'        => $task['status'] === 'failed' ? $task['error'] : null,
            'started_at'   => $task['started_at'],
            'finished_at'  => $task['finished_at'],
        ];
    }
}
