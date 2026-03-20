<?php
/**
 * Plugin Name: ProTalk AI Content Builder
 * Description: Генератор страниц на базе ИИ через роутер ProTalk. Создаёт страницы WordPress из сырых данных.
 * Version: 2.1
 * Author: ProTalk
 * License: GPL2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AIPG_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'AIPG_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

// Подключаем классы (порядок важен: зависимости первыми)
require_once AIPG_PLUGIN_PATH . 'includes/ProTalkRouterService.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-agent-tools.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-agent-logger.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-file-validator.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-file-text-extractor.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-session-store.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-background-runner.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-agent-runner.php';
require_once AIPG_PLUGIN_PATH . 'includes/class-ai-core.php';
require_once AIPG_PLUGIN_PATH . 'includes/admin-view.php';
require_once AIPG_PLUGIN_PATH . 'includes/logs-view.php';
require_once AIPG_PLUGIN_PATH . 'includes/debug-view.php';

/* ═══════════════════════════════════════════════════════════════
   КАСТОМНАЯ CAPABILITY
   ═══════════════════════════════════════════════════════════════
   Добавляем 'ptaicb_manage_ai' для гибкого управления доступом.
   По умолчанию даётся администраторам и редакторам.

   [БАГ 1 ИСПРАВЛЕН] Регистрация прав — ТОЛЬКО при активации плагина.
   Раньше add_cap() вызывался в admin_init при каждой загрузке админки,
   что создавало лишний UPDATE wp_user_roles на каждый запрос.
*/
function aipg_register_capability() {
    $role = get_role( 'administrator' );
    if ( $role && ! $role->has_cap( 'ptaicb_manage_ai' ) ) {
        $role->add_cap( 'ptaicb_manage_ai' );
    }

    $editor = get_role( 'editor' );
    if ( $editor && ! $editor->has_cap( 'ptaicb_manage_ai' ) ) {
        $editor->add_cap( 'ptaicb_manage_ai' );
    }
}

/**
 * Проверка доступа к плагину.
 * Используется во всех хендлерах вместо current_user_can('manage_options').
 */
function aipg_current_user_can() {
    return current_user_can( 'ptaicb_manage_ai' ) || current_user_can( 'manage_options' );
}

/* ═══════════════════════════════════════════════════════════════
   АКТИВАЦИЯ / ДЕАКТИВАЦИЯ
   ═══════════════════════════════════════════════════════════════ */
register_activation_hook( __FILE__, 'aipg_activate' );
function aipg_activate() {
    AIPG_AgentLogger::create_table();
    aipg_register_capability();
    aipg_migrate_settings_from_json();
}

/**
 * Однократная миграция настроек из settings.json → wp_options.
 * Запускается только при активации плагина.
 * После переноса данных JSON-файл удаляется.
 */
function aipg_migrate_settings_from_json() {
    $file = AIPG_PLUGIN_PATH . 'settings.json';

    if ( ! file_exists( $file ) ) {
        return;
    }

    $json = file_get_contents( $file );
    if ( $json === false ) {
        return;
    }

    $data = json_decode( $json, true );
    if ( ! is_array( $data ) ) {
        return;
    }

    // Переносим только если поля не пустые и в wp_options ещё нет значений
    if ( ! empty( $data['bot_id'] ) && ! get_option( 'ptaicb_bot_id' ) ) {
        update_option( 'ptaicb_bot_id', sanitize_text_field( $data['bot_id'] ), false );
    }
    if ( ! empty( $data['bot_token'] ) && ! get_option( 'ptaicb_bot_token' ) ) {
        update_option( 'ptaicb_bot_token', sanitize_text_field( $data['bot_token'] ), false );
    }
    if ( ! empty( $data['user_email'] ) && ! get_option( 'ptaicb_user_email' ) ) {
        update_option( 'ptaicb_user_email', sanitize_email( $data['user_email'] ), false );
    }

    // Удаляем JSON-файл — он больше не нужен
    @unlink( $file );
}

register_deactivation_hook( __FILE__, 'aipg_deactivate' );
function aipg_deactivate() {
    // Не удаляем таблицу при деактивации — только при удалении плагина
}

/* ═══════════════════════════════════════════════════════════════
   ИНИЦИАЛИЗАЦИЯ ФОНОВОГО РАННЕРА + АВТОСОЗДАНИЕ ТАБЛИЦЫ
   ═══════════════════════════════════════════════════════════════ */
add_action( 'plugins_loaded', function () {
    // Fallback: если таблица логов не создалась при активации — создаём
    AIPG_AgentLogger::ensure_table();
    // Инициализация фонового раннера
    AIPG_BackgroundRunner::init();
} );

/* ═══════════════════════════════════════════════════════════════
   МЕНЮ
   ═══════════════════════════════════════════════════════════════ */
add_action( 'admin_menu', 'aipg_register_menu' );
function aipg_register_menu() {

    // Корневой пункт меню → вкладка «Генератор»
    add_menu_page(
        'ProTalk AI Content Builder',
        'ProTalk AI',
        'ptaicb_manage_ai',
        'ai-page-generator',
        'aipg_render_admin_page',
        'dashicons-superhero',
        100
    );

    // Подпункт «Генератор» (дублирует корневой)
    add_submenu_page(
        'ai-page-generator',
        'Генератор страниц',
        'Генератор',
        'ptaicb_manage_ai',
        'ai-page-generator',
        'aipg_render_admin_page'
    );

    // Подпункт «Настройки»
    add_submenu_page(
        'ai-page-generator',
        'Настройки ProTalk AI',
        'Настройки',
        'ptaicb_manage_ai',
        'ai-page-generator-settings',
        'aipg_render_settings_page'
    );

    // Подпункт «Логи агента»
    add_submenu_page(
        'ai-page-generator',
        'Логи агента',
        'Логи',
        'ptaicb_manage_ai',
        'ai-page-generator-logs',
        'aipg_render_logs_page'
    );

    // Подпункт «Отладка»
    add_submenu_page(
        'ai-page-generator',
        'Отладка ProTalk AI',
        'Отладка',
        'ptaicb_manage_ai',
        'ai-page-generator-debug',
        'aipg_render_debug_page'
    );
}

/* ═══════════════════════════════════════════════════════════════
   СКРИПТЫ
   ═══════════════════════════════════════════════════════════════ */
add_action( 'admin_enqueue_scripts', 'aipg_enqueue_scripts' );
function aipg_enqueue_scripts( $hook ) {

    // Надёжная проверка через $_GET['page'] — работает всегда,
    // независимо от того, какой хук генерирует WordPress для подпунктов.
    $page = isset( $_GET['page'] ) ? sanitize_text_field( $_GET['page'] ) : '';
    $our_pages = [
        'ai-page-generator',
        'ai-page-generator-settings',
        'ai-page-generator-logs',
        'ai-page-generator-debug',
    ];

    if ( ! in_array( $page, $our_pages, true ) ) {
        return;
    }

    wp_enqueue_script(
        'aipg-script',
        AIPG_PLUGIN_URL . 'assets/script.js',
        [ 'jquery' ],
        '2.2',
        true
    );

    // Передаём серверные данные в JS
    $token_stats = AIPG_AgentLogger::get_token_stats();
    $session     = AIPG_SessionStore::get();

    wp_localize_script( 'aipg-script', 'aipg_ajax', [
        'ajax_url'       => admin_url( 'admin-ajax.php' ),
        'nonce'          => wp_create_nonce( 'aipg_generate_nonce' ),
        'agent_nonce'    => wp_create_nonce( 'aipg_agent_nonce' ),
        'settings_nonce' => wp_create_nonce( 'aipg_settings_nonce' ),
        'current_model'  => ProTalkRouterService::get_current_model(),
        'model_label'    => ProTalkRouterService::get_current_model_label(),
        'models'         => ProTalkRouterService::get_available_models(),
        // Серверные токены (заменяют localStorage)
        'tokens_total'   => $token_stats['total'],
        'tokens_today'   => $token_stats['today'],
        // Восстановление сессии
        'session'        => $session,
        // URL сайта для превью slug в плане
        'site_url'       => get_site_url(),
    ] );
}

/* ═══════════════════════════════════════════════════════════════
   AJAX-ОБРАБОТЧИКИ
   ═══════════════════════════════════════════════════════════════ */
add_action( 'wp_ajax_aipg_generate_page',      [ 'AIPG_Core', 'handle_generate' ] );
add_action( 'wp_ajax_aipg_get_settings',       [ 'AIPG_Core', 'handle_get_settings' ] );
add_action( 'wp_ajax_aipg_save_settings',      [ 'AIPG_Core', 'handle_save_settings' ] );
add_action( 'wp_ajax_aipg_save_model',         [ 'AIPG_Core', 'handle_save_model' ] );
add_action( 'wp_ajax_aipg_agent_analyze',      [ 'AIPG_Core', 'handle_agent_analyze' ] );
add_action( 'wp_ajax_aipg_agent_execute',      [ 'AIPG_Core', 'handle_agent_execute' ] );
add_action( 'wp_ajax_aipg_agent_publish',      [ 'AIPG_Core', 'handle_agent_publish' ] );
add_action( 'wp_ajax_aipg_task_status',        [ 'AIPG_Core', 'handle_task_status' ] );
add_action( 'wp_ajax_aipg_reset_tokens',       [ 'AIPG_Core', 'handle_reset_tokens' ] );
add_action( 'wp_ajax_aipg_clear_session',      [ 'AIPG_Core', 'handle_clear_session' ] );

/* [БАГ 4] Асинхронный AJAX-хендлер для фонового выполнения задач.
   Заменяет ненадёжный WP Cron на non-blocking HTTP-запрос к себе. */
add_action( 'wp_ajax_aipg_async_task', [ 'AIPG_BackgroundRunner', 'handle_async_task' ] );

/* ═══════════════════════════════════════════════════════════════
   AJAX-ХЕНДЛЕРЫ ОТЛАДКИ
   ═══════════════════════════════════════════════════════════════ */
add_action( 'wp_ajax_aipg_debug_db_status',    [ 'AIPG_Core', 'handle_debug_db_status' ] );
add_action( 'wp_ajax_aipg_debug_read_options',  [ 'AIPG_Core', 'handle_debug_read_options' ] );
add_action( 'wp_ajax_aipg_debug_write_options', [ 'AIPG_Core', 'handle_debug_write_options' ] );
add_action( 'wp_ajax_aipg_debug_raw_sql',       [ 'AIPG_Core', 'handle_debug_raw_sql' ] );
add_action( 'wp_ajax_aipg_debug_ajax_route',    [ 'AIPG_Core', 'handle_debug_ajax_route' ] );
