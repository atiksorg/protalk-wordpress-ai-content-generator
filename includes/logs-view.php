<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Страница «Логи агента» в админке.
 * Показывает историю запросов к ИИ с фильтрами и детальным просмотром.
 */
function aipg_render_logs_page() {

    // ─── Обработка действий ─────────────────────────────────────
    if ( isset( $_GET['action'] ) && $_GET['action'] === 'view' && isset( $_GET['log_id'] ) ) {
        aipg_render_log_detail( (int) $_GET['log_id'] );
        return;
    }

    if ( isset( $_POST['aipg_clear_logs'] ) && check_admin_referer( 'aipg_clear_logs', 'aipg_clear_nonce' ) ) {
        AIPG_AgentLogger::clear_logs();
        echo '<div class="notice notice-success is-dismissible"><p>Все логи удалены.</p></div>';
    }

    // ─── Фильтры ───────────────────────────────────────────────
    $current_action = isset( $_GET['filter_action'] ) ? sanitize_text_field( $_GET['filter_action'] ) : '';
    $current_status = isset( $_GET['filter_status'] ) ? sanitize_text_field( $_GET['filter_status'] ) : '';
    $paged          = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
    $per_page       = 20;
    $offset         = ( $paged - 1 ) * $per_page;

    $args = [
        'action'   => $current_action,
        'status'   => $current_status,
        'per_page' => $per_page,
        'offset'   => $offset,
    ];

    $logs  = AIPG_AgentLogger::get_logs( $args );
    $total = $logs['total'];
    $items = $logs['items'];
    $total_pages = (int) ceil( $total / $per_page );

    ?>
    <div class="wrap" id="ptaicb-wrap">

        <div class="ptaicb-header">
            <div class="ptaicb-header-left">
                <span class="dashicons dashicons-superhero ptaicb-logo"></span>
                <h1>ProTalk AI — Логи агента</h1>
            </div>
            <div class="ptaicb-header-right">
                <a href="<?php echo admin_url( 'admin.php?page=ai-page-generator' ); ?>" class="ptaicb-settings-link" title="Вернуться к генератору">
                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                    <span>Генератор</span>
                </a>
            </div>
        </div>

        <!-- Фильтры -->
        <div class="ptaicb-card" style="max-width:900px; padding: 20px 24px;">
            <form method="get" style="display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                <input type="hidden" name="page" value="ai-page-generator-logs">

                <select name="filter_action" style="min-width:140px;">
                    <option value="">Все действия</option>
                    <option value="analyze" <?php selected( $current_action, 'analyze' ); ?>>Анализ</option>
                    <option value="execute" <?php selected( $current_action, 'execute' ); ?>>Выполнение</option>
                    <option value="generate" <?php selected( $current_action, 'generate' ); ?>>Генерация</option>
                </select>

                <select name="filter_status" style="min-width:140px;">
                    <option value="">Все статусы</option>
                    <option value="success" <?php selected( $current_status, 'success' ); ?>>Успешно</option>
                    <option value="error" <?php selected( $current_status, 'error' ); ?>>Ошибка</option>
                    <option value="pending" <?php selected( $current_status, 'pending' ); ?>>В процессе</option>
                </select>

                <button type="submit" class="button">Фильтровать</button>

                <?php if ( $current_action || $current_status ) : ?>
                    <a href="<?php echo admin_url( 'admin.php?page=ai-page-generator-logs' ); ?>" class="button">Сбросить</a>
                <?php endif; ?>

                <span style="margin-left:auto; font-size:13px; color:#646970;">
                    Всего записей: <strong><?php echo number_format_i18n( $total ); ?></strong>
                </span>
            </form>
        </div>

        <!-- Таблица логов -->
        <div class="ptaicb-card" style="max-width:900px; padding:0; overflow:hidden;">
            <table class="ptaicb-logs-table">
                <thead>
                    <tr>
                        <th style="width:50px;">ID</th>
                        <th style="width:150px;">Дата</th>
                        <th style="width:80px;">Действие</th>
                        <th style="width:160px;">Модель</th>
                        <th style="width:80px;">Статус</th>
                        <th>Ввод</th>
                        <th style="width:80px;">Токены</th>
                        <th style="width:80px;">Время</th>
                        <th style="width:60px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( empty( $items ) ) : ?>
                    <tr>
                        <td colspan="9" style="text-align:center; padding:40px; color:#646970;">
                            Логи отсутствуют.
                        </td>
                    </tr>
                <?php else : ?>
                    <?php foreach ( $items as $item ) : ?>
                        <tr>
                            <td style="font-weight:600; color:#646970;"><?php echo $item['id']; ?></td>
                            <td style="font-size:12px; color:#646970;"><?php echo esc_html( $item['created_at'] ); ?></td>
                            <td>
                                <span class="ptaicb-action-badge ptaicb-action-<?php echo esc_attr( $item['action'] ); ?>">
                                    <?php
                                    $action_labels = [ 'analyze' => 'Анализ', 'execute' => 'Выполнение', 'generate' => 'Генерация' ];
                                    echo esc_html( $action_labels[ $item['action'] ] ?? $item['action'] );
                                    ?>
                                </span>
                            </td>
                            <td style="font-size:12px; color:#50575e;"><?php echo esc_html( $item['model'] ); ?></td>
                            <td>
                                <span class="ptaicb-status-badge ptaicb-status-<?php echo esc_attr( $item['status'] ); ?>">
                                    <?php
                                    $status_labels = [ 'success' => 'OK', 'error' => 'Ошибка', 'pending' => '…' ];
                                    echo esc_html( $status_labels[ $item['status'] ] ?? $item['status'] );
                                    ?>
                                </span>
                            </td>
                            <td style="font-size:12px; color:#50575e; max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="<?php echo esc_attr( $item['input_summary'] ?? '' ); ?>">
                                <?php echo esc_html( mb_substr( $item['input_summary'] ?? '', 0, 60 ) ); ?>
                            </td>
                            <td style="font-size:12px; font-weight:600;"><?php echo number_format_i18n( $item['tokens_used'] ); ?></td>
                            <td style="font-size:12px; color:#646970;">
                                <?php echo $item['duration_ms'] > 0 ? round( $item['duration_ms'] / 1000, 1 ) . 'с' : '—'; ?>
                            </td>
                            <td>
                                <a href="<?php echo esc_url( add_query_arg( [ 'page' => 'ai-page-generator-logs', 'action' => 'view', 'log_id' => $item['id'] ], admin_url( 'admin.php' ) ) ); ?>"
                                   class="button button-small" title="Подробнее">
                                    <span class="dashicons dashicons-visibility" style="font-size:14px;width:14px;height:14px;margin:0;"></span>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Пагинация -->
        <?php if ( $total_pages > 1 ) : ?>
        <div style="margin:16px 0; display:flex; gap:4px;">
            <?php for ( $p = 1; $p <= $total_pages; $p++ ) : ?>
                <?php if ( $p === $paged ) : ?>
                    <span class="button button-primary" disabled><?php echo $p; ?></span>
                <?php else : ?>
                    <a href="<?php echo esc_url( add_query_arg( [ 'paged' => $p, 'filter_action' => $current_action, 'filter_status' => $current_status ] ) ); ?>" class="button"><?php echo $p; ?></a>
                <?php endif; ?>
            <?php endfor; ?>
        </div>
        <?php endif; ?>

        <!-- Очистка логов -->
        <div class="ptaicb-card" style="max-width:900px; padding:16px 24px; margin-top:8px;">
            <form method="post" onsubmit="return confirm('Удалить ВСЕ логи? Это действие необратимо.');">
                <?php wp_nonce_field( 'aipg_clear_logs', 'aipg_clear_nonce' ); ?>
                <input type="hidden" name="aipg_clear_logs" value="1">
                <button type="submit" class="button button-link-delete">
                    <span class="dashicons dashicons-trash" style="margin-top:3px;"></span>&nbsp;Очистить все логи
                </button>
            </form>
        </div>

    </div>

    <?php aipg_inline_styles(); ?>
    <style>
    .ptaicb-logs-table { width: 100%; border-collapse: collapse; }
    .ptaicb-logs-table th { background: #f6f7f7; padding: 10px 14px; text-align: left; font-size: 12px; font-weight: 600; color: #50575e; border-bottom: 1px solid #dcdcde; }
    .ptaicb-logs-table td { padding: 10px 14px; border-bottom: 1px solid #f0f0f1; font-size: 13px; vertical-align: middle; }
    .ptaicb-logs-table tr:hover td { background: #f6f7f7; }

    .ptaicb-action-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
    .ptaicb-action-analyze { background: #e7f5fe; color: #0073aa; }
    .ptaicb-action-execute { background: #f0edff; color: #6c47ff; }
    .ptaicb-action-generate { background: #e7f5fe; color: #0073aa; }

    .ptaicb-status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
    .ptaicb-status-success { background: #d1fae5; color: #065f46; }
    .ptaicb-status-error { background: #fee2e2; color: #991b1b; }
    .ptaicb-status-pending { background: #fef3c7; color: #92400e; }
    </style>
    <?php
}

/**
 * Детальный просмотр одной записи лога.
 */
function aipg_render_log_detail( $log_id ) {
    $log = AIPG_AgentLogger::get_log( $log_id );

    if ( ! $log ) {
        echo '<div class="wrap"><div class="notice notice-error"><p>Запись лога не найдена.</p></div></div>';
        return;
    }

    $username = AIPG_AgentLogger::get_username( $log['user_id'] );
    $back_url = admin_url( 'admin.php?page=ai-page-generator-logs' );

    ?>
    <div class="wrap" id="ptaicb-wrap">

        <div class="ptaicb-header">
            <div class="ptaicb-header-left">
                <span class="dashicons dashicons-superhero ptaicb-logo"></span>
                <h1>Лог #<?php echo $log_id; ?></h1>
            </div>
            <div class="ptaicb-header-right">
                <a href="<?php echo esc_url( $back_url ); ?>" class="ptaicb-settings-link">
                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                    <span>Назад к логам</span>
                </a>
            </div>
        </div>

        <div class="ptaicb-card" style="max-width:900px;">
            <table class="ptaicb-detail-table">
                <tr>
                    <th>ID</th>
                    <td><?php echo $log['id']; ?></td>
                </tr>
                <tr>
                    <th>Дата</th>
                    <td><?php echo esc_html( $log['created_at'] ); ?></td>
                </tr>
                <tr>
                    <th>Пользователь</th>
                    <td><?php echo esc_html( $username ); ?> (ID: <?php echo $log['user_id']; ?>)</td>
                </tr>
                <tr>
                    <th>Действие</th>
                    <td><span class="ptaicb-action-badge ptaicb-action-<?php echo esc_attr( $log['action'] ); ?>"><?php echo esc_html( $log['action'] ); ?></span></td>
                </tr>
                <tr>
                    <th>Модель</th>
                    <td><?php echo esc_html( $log['model'] ); ?></td>
                </tr>
                <tr>
                    <th>Статус</th>
                    <td><span class="ptaicb-status-badge ptaicb-status-<?php echo esc_attr( $log['status'] ); ?>"><?php echo esc_html( $log['status'] ); ?></span></td>
                </tr>
                <tr>
                    <th>Токены</th>
                    <td><?php echo number_format_i18n( $log['tokens_used'] ); ?></td>
                </tr>
                <tr>
                    <th>Длительность</th>
                    <td><?php echo $log['duration_ms'] > 0 ? round( $log['duration_ms'] / 1000, 2 ) . ' сек' : '—'; ?></td>
                </tr>
                <tr>
                    <th>Ввод</th>
                    <td style="white-space:pre-wrap; font-size:13px; max-height:120px; overflow:auto;"><?php echo esc_html( $log['input_summary'] ); ?></td>
                </tr>
                <tr>
                    <th>Вывод</th>
                    <td style="white-space:pre-wrap; font-size:13px; max-height:120px; overflow:auto;"><?php echo esc_html( $log['output_summary'] ); ?></td>
                </tr>
                <?php if ( $log['status'] === 'error' ) : ?>
                <tr>
                    <th>Ошибка</th>
                    <td style="color:#991b1b; font-weight:500;"><?php echo esc_html( $log['error_message'] ); ?></td>
                </tr>
                <?php endif; ?>
            </table>
        </div>

        <!-- Сырые данные -->
        <div class="ptaicb-card" style="max-width:900px;">
            <h3 style="margin:0 0 12px; font-size:15px;">
                <span class="dashicons dashicons-code-standards" style="color:#6c47ff;"></span>
                Сырой запрос (raw_request)
            </h3>
            <pre class="ptaicb-raw-block"><?php echo esc_textarea( $log['raw_request'] ?? '(пусто)' ); ?></pre>
        </div>

        <div class="ptaicb-card" style="max-width:900px;">
            <h3 style="margin:0 0 12px; font-size:15px;">
                <span class="dashicons dashicons-code-standards" style="color:#6c47ff;"></span>
                Сырой ответ (raw_response)
            </h3>
            <pre class="ptaicb-raw-block"><?php echo esc_textarea( $log['raw_response'] ?? '(пусто)' ); ?></pre>
        </div>

    </div>

    <?php aipg_inline_styles(); ?>
    <style>
    .ptaicb-detail-table { width: 100%; border-collapse: collapse; }
    .ptaicb-detail-table th { text-align: left; padding: 10px 14px; font-size: 13px; font-weight: 600; color: #50575e; background: #f6f7f7; border: 1px solid #dcdcde; width: 160px; vertical-align: top; }
    .ptaicb-detail-table td { padding: 10px 14px; font-size: 13px; border: 1px solid #dcdcde; }
    .ptaicb-raw-block { background: #1d2327; color: #c3c4c7; padding: 16px; border-radius: 8px; font-size: 12px; line-height: 1.5; max-height: 400px; overflow: auto; white-space: pre-wrap; word-break: break-all; }
    .ptaicb-action-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
    .ptaicb-action-analyze { background: #e7f5fe; color: #0073aa; }
    .ptaicb-action-execute { background: #f0edff; color: #6c47ff; }
    .ptaicb-action-generate { background: #e7f5fe; color: #0073aa; }
    .ptaicb-status-badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
    .ptaicb-status-success { background: #d1fae5; color: #065f46; }
    .ptaicb-status-error { background: #fee2e2; color: #991b1b; }
    .ptaicb-status-pending { background: #fef3c7; color: #92400e; }
    </style>
    <?php
}
