<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_SessionStore
 *
 * Сохранение промежуточного состояния агента в WordPress transients.
 * Позволяет восстановить сессию после обновления страницы.
 *
 * Хранение: transient 'ptaicb_session_{user_id}' с TTL 2 часа.
 *
 * Структура данных:
 *   phase: 1|2|3
 *   raw_data: string
 *   plan: array|null
 *   summary: string|null
 *   drafts: array|null
 *   task_id: string|null (для фоновой задачи)
 *   created_at: timestamp
 */
class AIPG_SessionStore {

    /** Время жизни сессии в секундах (2 часа) */
    const TTL = 7200;

    /** Префикс transient-ключа */
    const KEY_PREFIX = 'ptaicb_session_';

    /* ═══════════════════════════════════════════════════════════
       ОСНОВНЫЕ МЕТОДЫ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Получить ключ transient для текущего пользователя.
     *
     * @return string
     */
    private static function get_key() {
        return self::KEY_PREFIX . get_current_user_id();
    }

    /**
     * Сохранить текущее состояние сессии.
     *
     * @param array $data  Ассоциативный массив с данными сессии
     */
    public static function save( array $data ) {
        $data['updated_at'] = current_time( 'mysql' );
        set_transient( self::get_key(), $data, self::TTL );
    }

    /**
     * Получить сохранённое состояние сессии.
     *
     * @return array|null  Массив данных или null если сессии нет
     */
    public static function get() {
        $data = get_transient( self::get_key() );
        return is_array( $data ) ? $data : null;
    }

    /**
     * Обновить отдельное поле сессии.
     *
     * @param string $key   Ключ поля
     * @param mixed  $value Значение
     */
    public static function set_field( $key, $value ) {
        $session = self::get();
        if ( $session === null ) {
            $session = [];
        }
        $session[ $key ] = $value;
        self::save( $session );
    }

    /**
     * Очистить сессию.
     */
    public static function clear() {
        delete_transient( self::get_key() );
    }

    /**
     * Проверить, есть ли активная сессия.
     *
     * @return bool
     */
    public static function has_session() {
        return self::get() !== null;
    }

    /**
     * Получить текущую фазу сессии (1, 2, 3 или 0 если нет сессии).
     *
     * @return int
     */
    public static function get_phase() {
        $session = self::get();
        return (int) ( $session['phase'] ?? 0 );
    }

    /* ═══════════════════════════════════════════════════════════
       УДОБНЫЕ МЕТОДЫ ДЛЯ ФАЗ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Сохранить состояние после анализа (фаза 2).
     *
     * @param string $raw_data  Исходные данные
     * @param array  $plan      План
     * @param string $summary   Резюме
     */
    public static function save_analysis( $raw_data, array $plan, $summary ) {
        self::save( [
            'phase'    => 2,
            'raw_data' => $raw_data,
            'plan'     => $plan,
            'summary'  => $summary,
            'drafts'   => [],
            'task_id'  => null,
        ] );
    }

    /**
     * Сохранить состояние после выполнения (фаза 3).
     *
     * @param array $drafts  Список черновиков
     */
    public static function save_execution( array $drafts ) {
        $session = self::get();
        self::save( [
            'phase'    => 3,
            'raw_data' => $session['raw_data'] ?? '',
            'plan'     => $session['plan'] ?? [],
            'summary'  => $session['summary'] ?? '',
            'drafts'   => $drafts,
            'task_id'  => null,
        ] );
    }

    /**
     * Сохранить ID фоновой задачи.
     *
     * @param string $task_id  Уникальный ID задачи
     */
    public static function save_task_id( $task_id ) {
        self::set_field( 'task_id', $task_id );
    }
}
