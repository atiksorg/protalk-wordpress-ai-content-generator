<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_AgentLogger
 *
 * Серверное логирование запросов/ответов ИИ-агента.
 * Хранит сырые данные для отладки при ошибках.
 *
 * Хранение: кастомная таблица wp_protalk_ai_content_builder_logs
 *
 * Структура записи:
 *   id, created_at, user_id, action, model, status,
 *   input_summary, output_summary, error_message,
 *   tokens_used, duration_ms, raw_request (longtext), raw_response (longtext)
 */
class AIPG_AgentLogger {

    const TABLE_NAME = 'protalk_ai_content_builder_logs';
    const MAX_LOGS_PER_USER = 100; // Автоочистка: оставляем последние N на пользователя

    /* ═══════════════════════════════════════════════════════════
       ИНИЦИАЛИЗАЦИЯ ТАБЛИЦЫ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Создаёт кастомную таблицу при активации плагина.
     */
    public static function create_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
            action varchar(50) NOT NULL DEFAULT '',
            model varchar(100) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            input_summary text,
            output_summary text,
            error_message text,
            tokens_used int(11) UNSIGNED NOT NULL DEFAULT 0,
            duration_ms int(11) UNSIGNED NOT NULL DEFAULT 0,
            raw_request longtext,
            raw_response longtext,
            PRIMARY KEY  (id),
            KEY idx_user_action (user_id, action),
            KEY idx_created (created_at),
            KEY idx_status (status)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }

    /**
     * Удаление таблицы при деактивации.
     */
    public static function drop_table() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;
        $wpdb->query( "DROP TABLE IF EXISTS {$table}" );
    }

    /* ═══════════════════════════════════════════════════════════
       ЗАПИСЬ ЛОГОВ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Начать новую запись лога (возвращает ID).
     *
     * @param string $action  Тип действия: analyze, execute, generate
     * @param string $model   Идентификатор модели
     * @param string $input   Краткое описание входных данных
     * @return int  ID созданной записи
     */
    public static function start( $action, $model = '', $input = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        $wpdb->insert( $table, [
            'created_at'    => current_time( 'mysql' ),
            'user_id'       => get_current_user_id(),
            'action'        => sanitize_text_field( $action ),
            'model'         => sanitize_text_field( $model ),
            'status'        => 'pending',
            'input_summary' => substr( sanitize_textarea_field( $input ), 0, 1000 ),
        ] );

        // Автоочистка старых записей
        self::cleanup_old_logs();

        return (int) $wpdb->insert_id;
    }

    /**
     * Записать успешный результат.
     *
     * @param int    $log_id        ID записи лога
     * @param string $output        Краткое описание результата
     * @param int    $tokens_used   Потрачено токенов
     * @param float  $duration_sec  Длительность в секундах
     * @param string $raw_request   Сырой запрос (JSON)
     * @param string $raw_response  Сырой ответ (JSON)
     */
    public static function finish_success( $log_id, $output = '', $tokens_used = 0, $duration_sec = 0, $raw_request = '', $raw_response = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        $wpdb->update( $table, [
            'status'         => 'success',
            'output_summary' => substr( sanitize_textarea_field( $output ), 0, 1000 ),
            'tokens_used'    => (int) $tokens_used,
            'duration_ms'    => (int) ( $duration_sec * 1000 ),
            'raw_request'    => $raw_request,
            'raw_response'   => $raw_response,
        ], [ 'id' => $log_id ] );
    }

    /**
     * Записать ошибку.
     *
     * @param int    $log_id        ID записи лога
     * @param string $error_message Текст ошибки
     * @param float  $duration_sec  Длительность в секундах
     * @param string $raw_request   Сырой запрос (JSON)
     * @param string $raw_response  Сырой ответ (JSON)
     */
    public static function finish_error( $log_id, $error_message = '', $duration_sec = 0, $raw_request = '', $raw_response = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        $wpdb->update( $table, [
            'status'        => 'error',
            'error_message' => substr( sanitize_textarea_field( $error_message ), 0, 2000 ),
            'duration_ms'   => (int) ( $duration_sec * 1000 ),
            'raw_request'   => $raw_request,
            'raw_response'  => $raw_response,
        ], [ 'id' => $log_id ] );
    }

    /* ═══════════════════════════════════════════════════════════
       ЧТЕНИЕ ЛОГОВ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Получить список логов с пагинацией и фильтрами.
     *
     * @param array $args  [ 'action' => '', 'status' => '', 'user_id' => 0, 'per_page' => 20, 'offset' => 0 ]
     * @return array  [ 'items' => [], 'total' => int ]
     */
    public static function get_logs( array $args = [] ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        $where  = [ '1=1' ];
        $values = [];

        if ( ! empty( $args['action'] ) ) {
            $where[]  = 'action = %s';
            $values[] = sanitize_text_field( $args['action'] );
        }

        if ( ! empty( $args['status'] ) ) {
            $where[]  = 'status = %s';
            $values[] = sanitize_text_field( $args['status'] );
        }

        if ( ! empty( $args['user_id'] ) ) {
            $where[]  = 'user_id = %d';
            $values[] = (int) $args['user_id'];
        }

        $where_sql = implode( ' AND ', $where );
        $per_page  = (int) ( $args['per_page'] ?? 20 );
        $offset    = (int) ( $args['offset'] ?? 0 );

        // Считаем общее количество
        $total = (int) $wpdb->get_var(
            $values
                ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $values )
                : "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}"
        );

        // Получаем записи
        if ( $values ) {
            $items = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, created_at, user_id, action, model, status, input_summary, output_summary, error_message, tokens_used, duration_ms FROM {$table} WHERE {$where_sql} ORDER BY created_at DESC LIMIT %d OFFSET %d",
                    array_merge( $values, [ $per_page, $offset ] )
                ),
                ARRAY_A
            );
        } else {
            $items = $wpdb->get_results(
                "SELECT id, created_at, user_id, action, model, status, input_summary, output_summary, error_message, tokens_used, duration_ms FROM {$table} WHERE {$where_sql} ORDER BY created_at DESC LIMIT {$per_page} OFFSET {$offset}",
                ARRAY_A
            );
        }

        return [
            'items' => $items ?: [],
            'total' => $total,
        ];
    }

    /**
     * Получить одну запись лога с полными данными (включая raw).
     *
     * @param int $log_id
     * @return array|null
     */
    public static function get_log( $log_id ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $log_id ),
            ARRAY_A
        );
    }

    /**
     * Удалить все логи (или только для конкретного пользователя).
     *
     * @param int $user_id  0 = все
     * @return int  Количество удалённых записей
     */
    public static function clear_logs( $user_id = 0 ) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        if ( $user_id ) {
            return (int) $wpdb->delete( $table, [ 'user_id' => (int) $user_id ] );
        }

        return (int) $wpdb->query( "TRUNCATE TABLE {$table}" );
    }

    /* ═══════════════════════════════════════════════════════════
       ВСПОМОГАТЕЛЬНЫЕ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Автоочистка: оставляем последние N записей на пользователя.
     */
    private static function cleanup_old_logs() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;
        $user_id = get_current_user_id();

        // Удаляем записи старше лимита для текущего пользователя
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$table} WHERE user_id = %d AND id NOT IN (
                SELECT id FROM (
                    SELECT id FROM {$table} WHERE user_id = %d ORDER BY created_at DESC LIMIT %d
                ) AS keep
            )",
            $user_id, $user_id, self::MAX_LOGS_PER_USER
        ) );
    }

    /**
     * Получить имя пользователя по ID.
     *
     * @param int $user_id
     * @return string
     */
    public static function get_username( $user_id ) {
        $user = get_userdata( $user_id );
        return $user ? $user->display_name : "User #{$user_id}";
    }

    /* ═══════════════════════════════════════════════════════════
       ПРОВЕРКА СУЩЕСТВОВАНИЯ ТАБЛИЦЫ
       Защита от fatal error если таблица не создалась при активации.
    ═══════════════════════════════════════════════════════════ */

    /**
     * Проверить, существует ли таблица логов в БД.
     *
     * @return bool
     */
    public static function table_exists() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;
        return ( $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table );
    }

    /**
     * Убедиться, что таблица существует. Если нет — создать.
     * Используется как fallback при plugins_loaded.
     */
    public static function ensure_table() {
        if ( ! self::table_exists() ) {
            self::create_table();
        }
    }

    /* ═══════════════════════════════════════════════════════════
       СТАТИСТИКА ТОКЕНОВ (замена AIPG_TokenTracker)
       [УЛУЧШ 2] Все запросы идут к кастомной таблице логов,
       без дублирования в wp_options.
    ═══════════════════════════════════════════════════════════ */

    /**
     * Получить сводную статистику расхода токенов через SQL.
     *
     * @return array  [ 'total' => int, 'today' => int, 'week' => int, 'month' => int ]
     */
    public static function get_token_stats() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        // Защита: если таблица не существует — возвращаем нули
        if ( ! self::table_exists() ) {
            return [ 'total' => 0, 'today' => 0, 'week' => 0, 'month' => 0 ];
        }

        $now      = current_time( 'mysql' );
        $today    = date( 'Y-m-d 00:00:00', strtotime( $now ) );
        $week_ago = date( 'Y-m-d 00:00:00', strtotime( '-7 days', strtotime( $now ) ) );
        $month_ago = date( 'Y-m-d 00:00:00', strtotime( '-30 days', strtotime( $now ) ) );

        // Один запрос с условным SUM через CASE
        $row = $wpdb->get_row( "
            SELECT
                COALESCE(SUM(tokens_used), 0) AS total,
                COALESCE(SUM(CASE WHEN created_at >= '{$today}' THEN tokens_used ELSE 0 END), 0) AS today,
                COALESCE(SUM(CASE WHEN created_at >= '{$week_ago}' THEN tokens_used ELSE 0 END), 0) AS week,
                COALESCE(SUM(CASE WHEN created_at >= '{$month_ago}' THEN tokens_used ELSE 0 END), 0) AS month
            FROM {$table}
            WHERE status = 'success'
        ", ARRAY_A );

        return [
            'total' => (int) ( $row['total'] ?? 0 ),
            'today' => (int) ( $row['today'] ?? 0 ),
            'week'  => (int) ( $row['week'] ?? 0 ),
            'month' => (int) ( $row['month'] ?? 0 ),
        ];
    }

    /**
     * Получить суммарный расход токенов (всего).
     *
     * @return int
     */
    public static function get_total_tokens() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        if ( ! self::table_exists() ) {
            return 0;
        }

        return (int) $wpdb->get_var( "SELECT COALESCE(SUM(tokens_used), 0) FROM {$table} WHERE status = 'success'" );
    }

    /**
     * Сбросить статистику токенов (обнулить tokens_used во всех записях логов).
     *
     * @return int  Количество обновлённых записей
     */
    public static function reset_tokens() {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE_NAME;

        if ( ! self::table_exists() ) {
            return 0;
        }

        return (int) $wpdb->query( "UPDATE {$table} SET tokens_used = 0 WHERE 1=1" );
    }
}
