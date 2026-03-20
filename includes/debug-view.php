<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ─── Вкладка «Отладка» ──────────────────────────────────────────────────────
function aipg_render_debug_page() {
    // Собираем статическую информацию о БД (доступна сразу при загрузке страницы)
    global $wpdb;
    $db_host     = DB_HOST;
    $db_name     = DB_NAME;
    $db_user     = DB_USER;
    $db_charset  = defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8';
    $db_collate  = defined( 'DB_COLLATE' ) ? DB_COLLATE : '';
    $db_prefix   = $wpdb->prefix;
    $db_version  = $wpdb->db_version();
    $php_version = PHP_VERSION;
    $wp_version  = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : 'неизвестно';
    $plugin_ver  = '2.3';
    $memory_limit = ini_get( 'memory_limit' );
    $max_exec_time = ini_get( 'max_execution_time' );
    $upload_max   = ini_get( 'upload_max_filesize' );
    $post_max     = ini_get( 'post_max_size' );

    // Пробуем подключение к БД
    $db_connected = false;
    $db_error_msg = '';
    $db_server_info = '';
    try {
        $db_connected = $wpdb->check_connection( false );
        if ( $db_connected ) {
            $db_server_info = $wpdb->get_var( 'SELECT VERSION()' );
        }
    } catch ( Exception $e ) {
        $db_error_msg = $e->getMessage();
    }

    // Проверяем наличие таблицы логов
    $table_name   = $wpdb->prefix . AIPG_AgentLogger::TABLE_NAME;
    $table_exists = AIPG_AgentLogger::table_exists();
    $table_rows   = $table_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" ) : 0;

    // Читаем настройки плагина напрямую
    $opt_bot_id     = get_option( 'ptaicb_bot_id',     '' );
    $opt_bot_token  = get_option( 'ptaicb_bot_token',  '' );
    $opt_user_email = get_option( 'ptaicb_user_email', '' );
    $opt_ai_model   = get_option( 'ptaicb_ai_model',   '' );
    ?>
    <div class="wrap" id="ptaicb-wrap">

        <div class="ptaicb-header">
            <div class="ptaicb-header-left">
                <span class="dashicons dashicons-superhero ptaicb-logo"></span>
                <h1>ProTalk AI — Отладка</h1>
            </div>
            <div class="ptaicb-header-right">
                <span class="ptaicb-model-badge" id="ptaicb-model-badge" title="Текущая модель ИИ">
                    <span class="dashicons dashicons-microchip"></span>
                    <span id="ptaicb-model-label">…</span>
                </span>
                <span class="ptaicb-tokens-badge" title="Суммарный расход токенов">
                    <span class="dashicons dashicons-chart-bar"></span>
                    <span id="ptaicb-tokens-display">0</span>&nbsp;токенов
                </span>
                <button type="button" class="ptaicb-gear-btn" id="ptaicb-gear-btn" title="Параметры модели ИИ">
                    <span class="dashicons dashicons-admin-generic"></span>
                </button>
            </div>
        </div>

        <div id="ptaicb-model-dropdown" class="ptaicb-model-dropdown" style="display:none;">
            <p class="ptaicb-dropdown-title">Выберите модель ИИ:</p>
            <ul id="ptaicb-model-list"></ul>
            <p class="ptaicb-dropdown-hint">Модель сохраняется в настройках сайта.</p>
        </div>

        <!-- ═══ БЛОК 1: Статус подключения к БД ═══ -->
        <div class="ptaicb-card">
            <h2 class="ptaicb-card-title">
                <span class="dashicons dashicons-database" style="color:#6c47ff;margin-right:6px;"></span>
                Статус подключения к базе данных
            </h2>

            <table class="ptaicb-debug-table">
                <tr>
                    <td class="ptaicb-debug-label">Статус</td>
                    <td>
                        <?php if ( $db_connected ) : ?>
                            <span class="ptaicb-status-badge ptaicb-status-ok">
                                <span class="dashicons dashicons-yes-alt"></span> Подключено
                            </span>
                        <?php else : ?>
                            <span class="ptaicb-status-badge ptaicb-status-fail">
                                <span class="dashicons dashicons-dismiss"></span> Ошибка подключения
                            </span>
                            <?php if ( $db_error_msg ) : ?>
                                <br><code style="color:#d63638;font-size:12px;"><?php echo esc_html( $db_error_msg ); ?></code>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Сервер БД</td>
                    <td><code><?php echo esc_html( $db_host ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">База данных</td>
                    <td><code><?php echo esc_html( $db_name ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Пользователь БД</td>
                    <td><code><?php echo esc_html( $db_user ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Версия MySQL</td>
                    <td><code><?php echo esc_html( $db_server_info ?: 'не определена' ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Префикс таблиц</td>
                    <td><code><?php echo esc_html( $db_prefix ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Кодировка</td>
                    <td><code><?php echo esc_html( $db_charset . ( $db_collate ? ' / ' . $db_collate : '' ) ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Таблица логов агента</td>
                    <td>
                        <?php if ( $table_exists ) : ?>
                            <span class="ptaicb-status-badge ptaicb-status-ok">
                                <span class="dashicons dashicons-yes-alt"></span>
                                <?php echo esc_html( $table_name ); ?> (<?php echo number_format_i18n( $table_rows ); ?> записей)
                            </span>
                        <?php else : ?>
                            <span class="ptaicb-status-badge ptaicb-status-fail">
                                <span class="dashicons dashicons-dismiss"></span>
                                Таблица <code><?php echo esc_html( $table_name ); ?></code> не найдена
                            </span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>

        <!-- ═══ БЛОК 2: Окружение ═══ -->
        <div class="ptaicb-card">
            <h2 class="ptaicb-card-title">
                <span class="dashicons dashicons-admin-settings" style="color:#6c47ff;margin-right:6px;"></span>
                Окружение
            </h2>

            <table class="ptaicb-debug-table">
                <tr>
                    <td class="ptaicb-debug-label">PHP</td>
                    <td><code><?php echo esc_html( $php_version ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">WordPress</td>
                    <td><code><?php echo esc_html( $wp_version ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Плагин</td>
                    <td><code>v<?php echo esc_html( $plugin_ver ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">memory_limit</td>
                    <td><code><?php echo esc_html( $memory_limit ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">max_execution_time</td>
                    <td><code><?php echo esc_html( $max_exec_time ); ?> сек</code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">upload_max_filesize</td>
                    <td><code><?php echo esc_html( $upload_max ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">post_max_size</td>
                    <td><code><?php echo esc_html( $post_max ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">ABSPATH</td>
                    <td><code style="font-size:11px;word-break:break-all;"><?php echo esc_html( ABSPATH ); ?></code></td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">Plugin path</td>
                    <td><code style="font-size:11px;word-break:break-all;"><?php echo esc_html( AIPG_PLUGIN_PATH ); ?></code></td>
                </tr>
            </table>
        </div>

        <!-- ═══ БЛОК 3: Настройки плагина в wp_options ═══ -->
        <div class="ptaicb-card">
            <h2 class="ptaicb-card-title">
                <span class="dashicons dashicons-admin-generic" style="color:#6c47ff;margin-right:6px;"></span>
                Настройки плагина в wp_options
            </h2>
            <p class="ptaicb-desc">Текущие значения, прочитанные напрямую из базы данных при загрузке страницы.</p>

            <table class="ptaicb-debug-table">
                <tr>
                    <td class="ptaicb-debug-label">ptaicb_bot_id</td>
                    <td>
                        <code id="ptaicb-debug-bot-id"><?php echo esc_html( $opt_bot_id ?: '(пусто)' ); ?></code>
                        <span class="ptaicb-debug-len">(<?php echo strlen( $opt_bot_id ); ?> символов)</span>
                    </td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">ptaicb_bot_token</td>
                    <td>
                        <code id="ptaicb-debug-bot-token"><?php echo esc_html( $opt_bot_token ? substr( $opt_bot_token, 0, 8 ) . '...' . substr( $opt_bot_token, -4 ) : '(пусто)' ); ?></code>
                        <span class="ptaicb-debug-len">(<?php echo strlen( $opt_bot_token ); ?> символов)</span>
                    </td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">ptaicb_user_email</td>
                    <td>
                        <code id="ptaicb-debug-user-email"><?php echo esc_html( $opt_user_email ?: '(пусто)' ); ?></code>
                        <span class="ptaicb-debug-len">(<?php echo strlen( $opt_user_email ); ?> символов)</span>
                    </td>
                </tr>
                <tr>
                    <td class="ptaicb-debug-label">ptaicb_ai_model</td>
                    <td>
                        <code id="ptaicb-debug-ai-model"><?php echo esc_html( $opt_ai_model ?: '(пусто)' ); ?></code>
                    </td>
                </tr>
            </table>
        </div>

        <!-- ═══ БЛОК 4: Кнопки тестирования ═══ -->
        <div class="ptaicb-card">
            <h2 class="ptaicb-card-title">
                <span class="dashicons dashicons-controls-play" style="color:#6c47ff;margin-right:6px;"></span>
                Тестирование
            </h2>
            <p class="ptaicb-desc">AJAX-запросы для проверки работы базы данных и чтения/записи опций в реальном времени.</p>

            <div class="ptaicb-debug-actions">
                <!-- Тест 1: Проверка подключения к БД через AJAX -->
                <div class="ptaicb-debug-test-block">
                    <h4>
                        <span class="dashicons dashicons-database"></span>
                        Тест подключения к БД
                    </h4>
                    <p class="description">Выполняет <code>SELECT 1</code> через <code>$wpdb</code> и возвращает время ответа.</p>
                    <button type="button" class="button button-secondary" id="ptaicb-test-db-connect">
                        <span class="dashicons dashicons-controls-play"></span>&nbsp;Проверить подключение
                    </button>
                    <div id="ptaicb-test-db-connect-result" class="ptaicb-debug-result" style="display:none;"></div>
                </div>

                <hr class="ptaicb-debug-hr">

                <!-- Тест 2: Чтение опций плагина через AJAX -->
                <div class="ptaicb-debug-test-block">
                    <h4>
                        <span class="dashicons dashicons-download"></span>
                        Тест чтения wp_options
                    </h4>
                    <p class="description">Читает все настройки плагина (<code>ptaicb_bot_id</code>, <code>ptaicb_bot_token</code>, <code>ptaicb_user_email</code>) через AJAX и показывает результат.</p>
                    <button type="button" class="button button-secondary" id="ptaicb-test-read-options">
                        <span class="dashicons dashicons-controls-play"></span>&nbsp;Прочитать настройки
                    </button>
                    <div id="ptaicb-test-read-options-result" class="ptaicb-debug-result" style="display:none;"></div>
                </div>

                <hr class="ptaicb-debug-hr">

                <!-- Тест 3: Запись и чтение тестовой опции -->
                <div class="ptaicb-debug-test-block">
                    <h4>
                        <span class="dashicons dashicons-upload"></span>
                        Тест записи/чтения wp_options
                    </h4>
                    <p class="description">Записывает тестовое значение в опцию <code>ptaicb_debug_test</code>, затем читает его обратно. Проверяет, что запись и чтение работают корректно.</p>
                    <button type="button" class="button button-secondary" id="ptaicb-test-write-options">
                        <span class="dashicons dashicons-controls-play"></span>&nbsp;Записать и прочитать тестовое значение
                    </button>
                    <div id="ptaicb-test-write-options-result" class="ptaicb-debug-result" style="display:none;"></div>
                </div>

                <hr class="ptaicb-debug-hr">

                <!-- Тест 4: Прямой SQL-запрос к wp_options -->
                <div class="ptaicb-debug-test-block">
                    <h4>
                        <span class="dashicons dashicons-search"></span>
                        Тест прямого SQL-запроса
                    </h4>
                    <p class="description">Выполняет прямой <code>SELECT</code> из таблицы <code>wp_options</code> для всех опций плагина. Показывает сырые данные из БД.</p>
                    <button type="button" class="button button-secondary" id="ptaicb-test-raw-sql">
                        <span class="dashicons dashicons-controls-play"></span>&nbsp;Выполнить SQL-запрос
                    </button>
                    <div id="ptaicb-test-raw-sql-result" class="ptaicb-debug-result" style="display:none;"></div>
                </div>

                <hr class="ptaicb-debug-hr">

                <!-- Тест 5: Проверка AJAX-маршрута -->
                <div class="ptaicb-debug-test-block">
                    <h4>
                        <span class="dashicons dashicons-admin-site"></span>
                        Тест AJAX-маршрута
                    </h4>
                    <p class="description">Проверяет, что AJAX-эндпоинт <code>admin-ajax.php</code> доступен и корректно обрабатывает запросы плагина.</p>
                    <button type="button" class="button button-secondary" id="ptaicb-test-ajax-route">
                        <span class="dashicons dashicons-controls-play"></span>&nbsp;Проверить AJAX
                    </button>
                    <div id="ptaicb-test-ajax-route-result" class="ptaicb-debug-result" style="display:none;"></div>
                </div>
            </div>
        </div>

    </div>

    <?php aipg_inline_styles(); ?>

    <!-- ═══ ВСТРОЕННАЯ ДИАГНОСТИКА (не зависит от script.js) ═══ -->
    <div class="ptaicb-card" style="border-color:#dba617;">
        <h2 class="ptaicb-card-title">
            <span class="dashicons dashicons-warning" style="color:#dba617;margin-right:6px;"></span>
            Диагностика загрузки скриптов
        </h2>
        <div id="ptaicb-script-diag"><em style="color:#646970;">Проверка после загрузки страницы…</em></div>
    </div>

    <script>
    /**
     * Диагностика скриптов — запускается ПОСЛЕ загрузки всех скриптов (футер).
     * Используем setTimeout(0) чтобы гарантировать, что jQuery(document).ready()
     * в script.js уже отработал и aipg_ajax инициализирован.
     */
    jQuery(document).ready(function($) {
        setTimeout(function() {
            var diag = document.getElementById('ptaicb-script-diag');
            if (!diag) return;

            var lines = [];
            lines.push('<table class="ptaicb-debug-table">');

            // 1. jQuery
            lines.push('<tr><td class="ptaicb-debug-label">jQuery</td><td>' +
                '<span class="ptaicb-status-badge ptaicb-status-ok"><span class="dashicons dashicons-yes-alt"></span> Загружен (v' + $.fn.jquery + ')</span>'
                + '</td></tr>');

            // 2. aipg_ajax (wp_localize_script)
            var hasAipg = (typeof aipg_ajax !== 'undefined');
            lines.push('<tr><td class="ptaicb-debug-label">aipg_ajax</td><td>' +
                (hasAipg
                    ? '<span class="ptaicb-status-badge ptaicb-status-ok"><span class="dashicons dashicons-yes-alt"></span> Определён</span>'
                    : '<span class="ptaicb-status-badge ptaicb-status-fail"><span class="dashicons dashicons-dismiss"></span> НЕ ОПРЕДЕЛЁН — wp_localize_script не сработал</span>')
                + '</td></tr>');

            if (hasAipg) {
                lines.push('<tr><td class="ptaicb-debug-label">ajax_url</td><td><code>' + (aipg_ajax.ajax_url || '(пусто)') + '</code></td></tr>');
                lines.push('<tr><td class="ptaicb-debug-label">settings_nonce</td><td><code>' + (aipg_ajax.settings_nonce ? aipg_ajax.settings_nonce.substring(0,12) + '...' : '(ПУСТО!)') + '</code></td></tr>');
                lines.push('<tr><td class="ptaicb-debug-label">current_model</td><td><code>' + (aipg_ajax.current_model || '(пусто)') + '</code></td></tr>');
            }

            // 3. Кнопки тестов
            var btnIds = ['ptaicb-test-db-connect','ptaicb-test-read-options','ptaicb-test-write-options','ptaicb-test-raw-sql','ptaicb-test-ajax-route'];
            var found = 0;
            btnIds.forEach(function(id) {
                if (document.getElementById(id)) found++;
            });
            lines.push('<tr><td class="ptaicb-debug-label">Кнопки тестов</td><td>' +
                (found === btnIds.length
                    ? '<span class="ptaicb-status-badge ptaicb-status-ok"><span class="dashicons dashicons-yes-alt"></span> Все ' + found + ' найдены</span>'
                    : '<span class="ptaicb-status-badge ptaicb-status-fail"><span class="dashicons dashicons-dismiss"></span> Найдено ' + found + ' из ' + btnIds.length + '</span>')
                + '</td></tr>');

            // 4. script.js в DOM (ищем по src)
            var scripts = document.querySelectorAll('script[src]');
            var aipgScripts = [];
            scripts.forEach(function(s) {
                if (s.src.indexOf('aipg') !== -1 || s.src.indexOf('script.js') !== -1) {
                    aipgScripts.push(s.src);
                }
            });
            lines.push('<tr><td class="ptaicb-debug-label">script.js в DOM</td><td>' +
                (aipgScripts.length > 0
                    ? '<span class="ptaicb-status-badge ptaicb-status-ok"><span class="dashicons dashicons-yes-alt"></span> ' + aipgScripts.length + ' шт</span><br><code style="font-size:11px;">' + aipgScripts.join('</code><br><code style="font-size:11px;">') + '</code>'
                    : '<span class="ptaicb-status-badge ptaicb-status-fail"><span class="dashicons dashicons-dismiss"></span> НЕ НАЙДЕН в &lt;script&gt; тегах</span>')
                + '</td></tr>');

            lines.push('</table>');
            diag.innerHTML = lines.join('');
        }, 100);
    });
    </script>

    <!-- Дополнительные стили для вкладки отладки -->
    <style>
    .ptaicb-debug-table {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }
    .ptaicb-debug-table td {
        padding: 10px 14px;
        font-size: 13px;
        border-bottom: 1px solid #f0f0f1;
        vertical-align: top;
    }
    .ptaicb-debug-table tr:last-child td {
        border-bottom: none;
    }
    .ptaicb-debug-label {
        font-weight: 600;
        color: #1d2327;
        width: 200px;
        white-space: nowrap;
    }
    .ptaicb-debug-table code {
        background: #f0f0f1;
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 12px;
        color: #2c3338;
    }
    .ptaicb-debug-len {
        font-size: 11px;
        color: #999;
        margin-left: 8px;
    }

    .ptaicb-status-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 13px;
        font-weight: 600;
        padding: 3px 10px;
        border-radius: 20px;
    }
    .ptaicb-status-badge .dashicons {
        font-size: 16px !important;
        width: 16px !important;
        height: 16px !important;
    }
    .ptaicb-status-ok {
        background: #f0fdf4;
        color: #166534;
        border: 1px solid #bbf7d0;
    }
    .ptaicb-status-ok .dashicons { color: #00a32a; }
    .ptaicb-status-fail {
        background: #fef2f2;
        color: #991b1b;
        border: 1px solid #fecaca;
    }
    .ptaicb-status-fail .dashicons { color: #d63638; }

    .ptaicb-debug-actions {
        display: flex;
        flex-direction: column;
        gap: 0;
    }
    .ptaicb-debug-test-block {
        padding: 4px 0;
    }
    .ptaicb-debug-test-block h4 {
        margin: 0 0 6px;
        font-size: 15px;
        color: #1d2327;
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .ptaicb-debug-test-block h4 .dashicons {
        font-size: 18px !important;
        width: 18px !important;
        height: 18px !important;
        color: #6c47ff;
    }
    .ptaicb-debug-test-block .description {
        margin: 0 0 12px;
        font-size: 13px;
        color: #646970;
    }
    .ptaicb-debug-test-block .description code {
        background: #f0f0f1;
        padding: 1px 6px;
        border-radius: 3px;
        font-size: 12px;
    }
    .ptaicb-debug-test-block .button .dashicons {
        font-size: 16px !important;
        width: 16px !important;
        height: 16px !important;
        margin-top: 3px;
    }
    .ptaicb-debug-hr {
        margin: 20px 0;
        border: none;
        border-top: 1px solid #e2e4e7;
    }

    .ptaicb-debug-result {
        margin-top: 12px;
        padding: 14px 18px;
        border-radius: 8px;
        font-size: 13px;
        line-height: 1.7;
        max-height: 400px;
        overflow-y: auto;
    }
    .ptaicb-debug-result.is-success {
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        color: #166534;
    }
    .ptaicb-debug-result.is-error {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #991b1b;
    }
    .ptaicb-debug-result pre {
        margin: 8px 0 0;
        padding: 12px;
        background: rgba(0,0,0,.04);
        border-radius: 6px;
        font-size: 12px;
        line-height: 1.6;
        white-space: pre-wrap;
        word-break: break-all;
        overflow-x: auto;
    }
    .ptaicb-debug-result code {
        background: rgba(0,0,0,.06);
        padding: 1px 5px;
        border-radius: 3px;
        font-size: 12px;
    }
    .ptaicb-debug-result table {
        width: 100%;
        border-collapse: collapse;
        margin: 8px 0 0;
    }
    .ptaicb-debug-result table th,
    .ptaicb-debug-result table td {
        padding: 6px 10px;
        font-size: 12px;
        border: 1px solid rgba(0,0,0,.08);
        text-align: left;
    }
    .ptaicb-debug-result table th {
        background: rgba(0,0,0,.04);
        font-weight: 600;
    }
    </style>
    <?php
}
