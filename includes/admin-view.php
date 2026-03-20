<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ─── Вкладка «Генератор» ─────────────────────────────────────────────────────
function aipg_render_admin_page() {
    ?>
    <div class="wrap" id="ptaicb-wrap">

        <!-- Шапка -->
        <div class="ptaicb-header">
            <div class="ptaicb-header-left">
                <span class="dashicons dashicons-superhero ptaicb-logo"></span>
                <h1>ProTalk AI Content Builder</h1>
            </div>
            <div class="ptaicb-header-right">
                <span class="ptaicb-model-badge" id="ptaicb-model-badge" title="Текущая модель ИИ">
                    <span class="dashicons dashicons-microchip"></span>
                    <span id="ptaicb-model-label">…</span>
                </span>
                <span class="ptaicb-tokens-badge" title="Суммарный расход токенов за все сессии">
                    <span class="dashicons dashicons-chart-bar"></span>
                    <span id="ptaicb-tokens-display">0</span>&nbsp;токенов
                </span>
                <button type="button" class="ptaicb-gear-btn" id="ptaicb-gear-btn" title="Параметры модели ИИ">
                    <span class="dashicons dashicons-admin-generic"></span>
                </button>
                <a href="<?php echo admin_url( 'admin.php?page=ai-page-generator-settings' ); ?>" class="ptaicb-settings-link" title="Открыть настройки плагина">
                    <span class="dashicons dashicons-admin-tools"></span>
                    <span>Настройки</span>
                </a>
                <a href="<?php echo admin_url( 'admin.php?page=ai-page-generator-logs' ); ?>" class="ptaicb-settings-link" title="Логи агента">
                    <span class="dashicons dashicons-database"></span>
                    <span>Логи</span>
                </a>
            </div>
        </div>

        <!-- Дропдаун выбора модели -->
        <div id="ptaicb-model-dropdown" class="ptaicb-model-dropdown" style="display:none;">
            <p class="ptaicb-dropdown-title">Выберите модель ИИ:</p>
            <ul id="ptaicb-model-list"></ul>
            <p class="ptaicb-dropdown-hint">Модель сохраняется в настройках сайта.</p>
        </div>

        <!-- ФАЗА 1: Ввод данных -->
        <div class="ptaicb-card" id="ptaicb-phase-1">
            <h2 class="ptaicb-card-title">Шаг 1. Постановка задачи</h2>
            <p class="ptaicb-desc">Опишите, что нужно сделать. ИИ-агент проанализирует текущий сайт и предложит план действий.</p>

            <form id="aipg-agent-form">
                <textarea
                    id="raw_data"
                    name="raw_data"
                    rows="8"
                    class="ptaicb-textarea"
                    placeholder="Например: «Создай страницу 'О нас' с историей компании и обнови главную страницу, добавив блок преимуществ...»"
                ></textarea>

                <div class="ptaicb-file-upload" id="ptaicb-file-upload">
                    <input type="file" id="ptaicb-files" name="ptaicb_files[]" multiple accept="image/*,.pdf,.doc,.docx,.txt" style="display:none;">
                    <div class="ptaicb-file-upload-zone" id="ptaicb-file-upload-zone">
                        <span class="dashicons dashicons-cloud-upload"></span>
                        <p>Перетащите файлы сюда или <strong>нажмите для выбора</strong></p>
                        <p class="ptaicb-file-hint">Поддерживаются изображения, PDF, DOCX, TXT. Файлы будут загружены в медиабиблиотеку.</p>
                    </div>
                    <div id="ptaicb-file-list" class="ptaicb-file-list"></div>
                </div>

                <div class="ptaicb-actions">
                    <button type="submit" class="button button-primary button-large" id="aipg-analyze-btn">
                        <span class="dashicons dashicons-search"></span>&nbsp;Анализировать и составить план
                    </button>
                </div>
            </form>
            <div id="aipg-analyze-error" class="ptaicb-result is-error" style="display:none;"></div>
        </div>

        <!-- ФАЗА 2: Утверждение плана -->
        <div class="ptaicb-card ptaicb-card-wide" id="ptaicb-phase-2" style="display:none;">
            <div class="ptaicb-phase2-header">
                <div>
                    <h2 class="ptaicb-card-title" style="margin-bottom:6px;">Шаг 2. Редактирование и утверждение плана</h2>
                    <p class="ptaicb-desc" id="ptaicb-plan-summary" style="margin-bottom:0;"></p>
                </div>
                <div class="ptaicb-plan-controls">
                    <span class="ptaicb-selected-count" id="ptaicb-selected-count">
                        <span class="dashicons dashicons-yes-alt"></span>
                        <span id="ptaicb-selected-num">0</span> из <span id="ptaicb-total-num">0</span> выбрано
                    </span>
                    <button type="button" class="button button-secondary ptaicb-select-all-btn" id="ptaicb-select-all-btn">
                        <span class="dashicons dashicons-yes"></span> Выбрать все
                    </button>
                    <button type="button" class="button button-secondary ptaicb-select-all-btn" id="ptaicb-deselect-all-btn">
                        <span class="dashicons dashicons-no"></span> Снять все
                    </button>
                </div>
            </div>

            <div class="ptaicb-plan-container" id="ptaicb-plan-container">
                <!-- Интерактивные карточки шагов плана будут добавлены через JS -->
            </div>

            <div class="ptaicb-actions" style="margin-top: 24px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                <button type="button" class="button button-primary button-large" id="aipg-execute-btn">
                    <span class="dashicons dashicons-yes-alt"></span>&nbsp;Утвердить и выполнить выбранные
                </button>
                <button type="button" class="button button-secondary button-large" id="aipg-cancel-plan-btn">
                    <span class="dashicons dashicons-arrow-left-alt"></span>&nbsp;Назад
                </button>
                <span class="ptaicb-execute-hint" id="ptaicb-execute-hint" style="display:none; color:#d63638; font-size:13px;">
                    <span class="dashicons dashicons-warning"></span> Выберите хотя бы один пункт
                </span>
            </div>
            <div id="aipg-execute-error" class="ptaicb-result is-error" style="display:none;"></div>
        </div>

        <!-- ФАЗА 3: Выполнение и Публикация -->
        <div class="ptaicb-card" id="ptaicb-phase-3" style="display:none;">
            <h2 class="ptaicb-card-title">Шаг 3. Результат и Публикация</h2>
            <p class="ptaicb-desc">Агент создал черновики. Проверьте их перед публикацией на сайте.</p>

            <!-- Прогресс-бар фоновой задачи -->
            <div id="ptaicb-progress-wrap" style="display:none; margin-bottom: 24px;">
                <div class="ptaicb-progress-bar">
                    <div class="ptaicb-progress-fill" id="ptaicb-progress-fill"></div>
                </div>
                <p class="ptaicb-progress-msg" id="ptaicb-progress-msg">Ожидание запуска…</p>
            </div>

            <div class="ptaicb-log-container" id="ptaicb-log-container">
                <!-- Лог выполнения -->
            </div>

            <div class="ptaicb-drafts-container" id="ptaicb-drafts-container" style="margin-top: 24px;">
                <!-- Карточки черновиков с кнопками предпросмотра -->
            </div>

            <div class="ptaicb-actions" style="margin-top: 24px; display: flex; gap: 12px;">
                <button type="button" class="button button-primary button-large" id="aipg-publish-btn" style="display:none;">
                    <span class="dashicons dashicons-megaphone"></span>&nbsp;Опубликовать всё
                </button>
                <button type="button" class="button button-secondary button-large" id="aipg-reset-btn" style="display:none;">
                    Завершить (оставить в черновиках)
                </button>
            </div>
            <div id="aipg-publish-result" class="ptaicb-result" style="display:none;"></div>
        </div>

    </div>

    <?php aipg_inline_styles(); ?>
    <?php
}

// ─── Вкладка «Настройки» ─────────────────────────────────────────────────────
function aipg_render_settings_page() {
    // Читаем из settings.json — единственный источник правды.
    // get_option() здесь не используется: настройки хранятся в файле, а не в wp_options.
    $settings   = AIPG_Core::read_settings();
    $bot_id     = esc_attr( $settings['bot_id'] );
    $bot_token  = esc_attr( $settings['bot_token'] );
    $user_email = esc_attr( $settings['user_email'] );
    $token_stats = AIPG_AgentLogger::get_token_stats();
    ?>
    <div class="wrap" id="ptaicb-wrap">

        <div class="ptaicb-header">
            <div class="ptaicb-header-left">
                <span class="dashicons dashicons-superhero ptaicb-logo"></span>
                <h1>ProTalk AI — Настройки</h1>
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

        <div class="ptaicb-card" style="max-width:600px;">
            <p class="ptaicb-desc">
                Укажите учётные данные для доступа к роутеру ProTalk AI.<br>
                Они хранятся в базе данных WordPress и используются для всех запросов к ИИ.
            </p>

            <form id="ptaicb-settings-form" action="#" onsubmit="return false;">
                <div class="ptaicb-field">
                    <label for="ptaicb-bot-id" class="ptaicb-label">Bot ID</label>
                    <input type="text" id="ptaicb-bot-id" name="bot_id" value="<?php echo $bot_id; ?>" class="regular-text" placeholder="12345" autocomplete="off" />
                </div>
                <div class="ptaicb-field">
                    <label for="ptaicb-bot-token" class="ptaicb-label">Bot Token</label>
                    <input type="password" id="ptaicb-bot-token" name="bot_token" value="<?php echo $bot_token; ?>" class="regular-text" placeholder="XXXXXXXXXXXXXXXXXXXXX" autocomplete="new-password" />
                </div>
                <div class="ptaicb-field">
                    <label for="ptaicb-user-email" class="ptaicb-label">User Email</label>
                    <input type="email" id="ptaicb-user-email" name="user_email" value="<?php echo $user_email; ?>" class="regular-text" placeholder="user@mail.com" />
                </div>
                <div class="ptaicb-actions">
                    <button type="submit" class="button button-primary button-large" id="ptaicb-save-btn">
                        <span class="dashicons dashicons-saved"></span>&nbsp;Сохранить настройки
                    </button>
                </div>
            </form>

            <div id="ptaicb-settings-result" class="ptaicb-result" style="display:none; margin-top:16px;"></div>

            <!-- Скрытая диагностика: показывает текущие значения опций из БД -->
            <?php
            $diag_bot_id     = get_option( 'ptaicb_bot_id',     '' );
            $diag_bot_token  = get_option( 'ptaicb_bot_token',  '' );
            $diag_user_email = get_option( 'ptaicb_user_email', '' );
            $diag_is_empty   = ( empty( $diag_bot_id ) && empty( $diag_bot_token ) && empty( $diag_user_email ) );
            ?>
            <?php if ( $diag_is_empty ) : ?>
            <div  onclick="alert('test');" class="ptaicb-result is-error" style="margin-top:16px;">
                <strong>⚠ Диагностика:</strong> Все настройки пустые в базе данных WordPress.
                Если вы только что сохранили настройки — попробуйте обновить страницу (F5).
                Если после обновления поля всё равно пустые — возможно, на сайте установлен плагин кэширования,
                который блокирует запись опций, или есть проблема с правами доступа к БД
            </div>
            <?php endif; ?>

            <hr style="margin: 24px 0; border-color: #e0e0e0;">
            <h3 style="margin:0 0 8px;">Статистика токенов</h3>
            <p class="description" style="margin-bottom:12px;">
                Расход токенов хранится в базе данных WordPress (серверно).<br>
                Данные не теряются при очистке кэша браузера.
            </p>
            <table class="ptaicb-stats-table">
                <tr>
                    <td>Всего</td>
                    <td><strong id="ptaicb-tokens-stat"><?php echo number_format_i18n( $token_stats['total'] ); ?></strong></td>
                </tr>
                <tr>
                    <td>Сегодня</td>
                    <td><strong><?php echo number_format_i18n( $token_stats['today'] ); ?></strong></td>
                </tr>
                <tr>
                    <td>За 7 дней</td>
                    <td><strong><?php echo number_format_i18n( $token_stats['week'] ); ?></strong></td>
                </tr>
                <tr>
                    <td>За 30 дней</td>
                    <td><strong><?php echo number_format_i18n( $token_stats['month'] ); ?></strong></td>
                </tr>
            </table>
            <div style="margin-top:12px;">
                <button type="button" class="button button-secondary" id="ptaicb-reset-tokens">
                    <span class="dashicons dashicons-trash"></span>&nbsp;Сбросить счётчик
                </button>
            </div>
        </div>

    </div>

    <?php aipg_inline_styles(); ?>
    <?php
}

// ─── Общие стили ─────────────────────────────────────────────────────────────
function aipg_inline_styles() {
    ?>
    <style>
    #ptaicb-wrap { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }

    .ptaicb-header { display: flex; align-items: center; justify-content: space-between; margin: 16px 0 12px; flex-wrap: wrap; gap: 8px; }
    .ptaicb-header-left { display: flex; align-items: center; gap: 10px; }
    .ptaicb-header-left h1 { margin: 0; font-size: 22px; line-height: 1.3; }
    .ptaicb-logo { font-size: 28px !important; color: #6c47ff; }
    .ptaicb-header-right { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }

    .ptaicb-model-badge, .ptaicb-tokens-badge {
        display: inline-flex; align-items: center; gap: 4px; font-size: 11px; color: #666;
        background: #f0f0f1; border: 1px solid #ddd; border-radius: 20px; padding: 3px 10px; white-space: nowrap;
    }
    .ptaicb-model-badge .dashicons, .ptaicb-tokens-badge .dashicons { font-size: 13px !important; width: 13px; height: 13px; color: #6c47ff; }

    .ptaicb-gear-btn {
        background: none; border: 1px solid #ddd; border-radius: 50%; width: 32px; height: 32px;
        cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0;
        transition: background .15s, border-color .15s, transform .2s; color: #555;
    }
    .ptaicb-gear-btn:hover { background: #f0f0f1; border-color: #aaa; }
    .ptaicb-gear-btn.active { background: #6c47ff; border-color: #6c47ff; color: #fff; transform: rotate(60deg); }
    .ptaicb-gear-btn .dashicons { font-size: 16px !important; width: 16px; height: 16px; }

    .ptaicb-settings-link {
        display: inline-flex; align-items: center; gap: 5px; font-size: 12px; color: #50575e;
        text-decoration: none; padding: 4px 10px; border-radius: 6px; border: 1px solid #ddd;
        transition: all .15s; white-space: nowrap;
    }
    .ptaicb-settings-link:hover { background: #f0edff; border-color: #6c47ff; color: #6c47ff; }
    .ptaicb-settings-link .dashicons { font-size: 15px !important; width: 15px; height: 15px; }

    .ptaicb-model-dropdown {
        background: #fff; border: 1px solid #ddd; border-radius: 8px; padding: 14px 18px;
        margin-bottom: 16px; max-width: 480px; box-shadow: 0 4px 16px rgba(0,0,0,.08);
    }
    .ptaicb-dropdown-title { font-weight: 600; font-size: 13px; margin: 0 0 10px; color: #333; }
    .ptaicb-dropdown-hint { font-size: 11px; color: #999; margin: 10px 0 0; }
    #ptaicb-model-list { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: 4px; }
    #ptaicb-model-list li {
        display: flex; align-items: center; gap: 8px; padding: 7px 10px; border-radius: 6px;
        cursor: pointer; font-size: 13px; color: #333; transition: background .12s; border: 1px solid transparent;
    }
    #ptaicb-model-list li:hover { background: #f5f3ff; border-color: #d4c8ff; }
    #ptaicb-model-list li.selected { background: #ede9ff; border-color: #6c47ff; color: #6c47ff; font-weight: 600; }
    #ptaicb-model-list li .dashicons { font-size: 14px !important; width: 14px; height: 14px; color: #6c47ff; opacity: 0; }
    #ptaicb-model-list li.selected .dashicons { opacity: 1; }
    .ptaicb-model-saving { font-size: 11px; color: #999; margin-left: auto; }

    .ptaicb-card { background: #fff; border: 1px solid #e2e4e7; border-radius: 12px; padding: 32px; max-width: 820px; box-shadow: 0 4px 24px rgba(0,0,0,.04); margin-bottom: 24px; transition: box-shadow 0.3s ease; }
    .ptaicb-card-wide { max-width: 1100px; }
    .ptaicb-card:hover { box-shadow: 0 6px 32px rgba(0,0,0,.08); }
    .ptaicb-card-title { margin: 0 0 16px; font-size: 20px; font-weight: 600; color: #1d2327; }
    .ptaicb-desc { color: #50575e; margin: 0 0 24px; font-size: 15px; line-height: 1.6; }

    .ptaicb-label { display: block; font-weight: 600; font-size: 14px; margin-bottom: 8px; color: #1d2327; }
    .ptaicb-textarea { width: 100%; font-family: inherit; font-size: 14px; border: 1px solid #8c8f94; border-radius: 8px; padding: 16px; resize: vertical; box-sizing: border-box; transition: border-color .15s, box-shadow .15s; line-height: 1.5; margin-bottom: 20px; }
    .ptaicb-textarea:focus { border-color: #6c47ff; outline: none; box-shadow: 0 0 0 3px rgba(108,71,255,.15); }

    .ptaicb-file-upload { margin-bottom: 24px; }
    .ptaicb-file-upload-zone { border: 2px dashed #c3c4c7; border-radius: 8px; padding: 32px 20px; text-align: center; cursor: pointer; transition: all 0.2s ease; background: #f6f7f7; }
    .ptaicb-file-upload-zone:hover, .ptaicb-file-upload-zone.dragover { border-color: #6c47ff; background: #f0edff; }
    .ptaicb-file-upload-zone .dashicons { font-size: 48px !important; width: 48px; height: 48px; color: #8c8f94; margin-bottom: 12px; transition: color 0.2s ease; }
    .ptaicb-file-upload-zone:hover .dashicons, .ptaicb-file-upload-zone.dragover .dashicons { color: #6c47ff; }
    .ptaicb-file-upload-zone p { margin: 0 0 8px; font-size: 15px; color: #3c434a; }
    .ptaicb-file-hint { font-size: 13px !important; color: #8c8f94 !important; margin: 0 !important; }
    .ptaicb-file-list { display: flex; flex-direction: column; gap: 8px; margin-top: 16px; }
    .ptaicb-file-item { display: flex; align-items: center; justify-content: space-between; padding: 10px 16px; background: #fff; border: 1px solid #dcdcde; border-radius: 6px; font-size: 13px; }
    .ptaicb-file-item-name { display: flex; align-items: center; gap: 8px; color: #2c3338; font-weight: 500; }
    .ptaicb-file-item-remove { color: #d63638; cursor: pointer; background: none; border: none; padding: 4px; display: flex; align-items: center; justify-content: center; border-radius: 4px; transition: background 0.15s; }
    .ptaicb-file-item-remove:hover { background: #fcf0f1; }

    .ptaicb-field { margin-bottom: 20px; }
    .ptaicb-field input.regular-text { width: 100%; max-width: 400px; border-radius: 8px; border: 1px solid #8c8f94; padding: 10px 14px; font-size: 14px; transition: border-color .15s, box-shadow .15s; }
    .ptaicb-field input.regular-text:focus { border-color: #6c47ff; outline: none; box-shadow: 0 0 0 3px rgba(108,71,255,.15); }

    .ptaicb-actions .button-primary { background: #6c47ff; border-color: #6c47ff; display: inline-flex; align-items: center; gap: 8px; padding: 6px 20px; font-size: 14px; font-weight: 500; border-radius: 6px; transition: background 0.2s, transform 0.1s; }
    .ptaicb-actions .button-primary:hover { background: #5a38e0; border-color: #5a38e0; transform: translateY(-1px); }
    .ptaicb-actions .button-primary:active { transform: translateY(0); }
    .ptaicb-actions .button-primary .dashicons { font-size: 18px !important; width: 18px; height: 18px; }
    
    .ptaicb-actions .button-secondary { display: inline-flex; align-items: center; gap: 8px; padding: 6px 20px; font-size: 14px; font-weight: 500; border-radius: 6px; transition: background 0.2s, border-color 0.2s; }

    .ptaicb-result { margin-top: 20px; padding: 16px 20px; border-radius: 8px; font-size: 14px; line-height: 1.6; }
    .ptaicb-result.is-success { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .ptaicb-result.is-error   { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .ptaicb-result a { color: #6c47ff; font-weight: 600; text-decoration: none; }
    .ptaicb-result a:hover { text-decoration: underline; }

    /* ── Прогресс-бар фоновой задачи ── */
    .ptaicb-progress-bar { width: 100%; height: 8px; background: #e2e4e7; border-radius: 4px; overflow: hidden; }
    .ptaicb-progress-fill { height: 100%; width: 0%; background: linear-gradient(90deg, #6c47ff, #a78bfa); border-radius: 4px; transition: width 0.5s ease; }
    .ptaicb-progress-msg { font-size: 13px; color: #50575e; margin: 8px 0 0; }

    /* ── Шапка фазы 2 ── */
    .ptaicb-phase2-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 24px; flex-wrap: wrap; }
    .ptaicb-plan-controls { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; flex-shrink: 0; }
    .ptaicb-selected-count { display: inline-flex; align-items: center; gap: 5px; font-size: 13px; color: #50575e; background: #f0f0f1; border-radius: 20px; padding: 4px 12px; white-space: nowrap; }
    .ptaicb-selected-count .dashicons { font-size: 14px !important; width: 14px; height: 14px; color: #6c47ff; }
    .ptaicb-select-all-btn { display: inline-flex !important; align-items: center; gap: 4px; font-size: 12px !important; padding: 4px 10px !important; }
    .ptaicb-select-all-btn .dashicons { font-size: 14px !important; width: 14px; height: 14px; }

    /* ── Интерактивные карточки плана ── */
    .ptaicb-plan-step {
        display: grid;
        grid-template-columns: 40px 1fr auto;
        gap: 0 16px;
        padding: 0;
        border: 2px solid #e2e4e7;
        border-radius: 10px;
        margin-bottom: 12px;
        background: #fff;
        transition: border-color 0.2s, box-shadow 0.2s;
        overflow: hidden;
        position: relative;
    }
    .ptaicb-plan-step.is-selected { border-color: #6c47ff; box-shadow: 0 0 0 3px rgba(108,71,255,.08); }
    .ptaicb-plan-step.is-excluded { border-color: #ddd; opacity: 0.55; }
    .ptaicb-plan-step.is-excluded .ptaicb-plan-step-body { background: #f9f9f9; }

    /* Левая полоска-чекбокс */
    .ptaicb-plan-step-check {
        display: flex; align-items: flex-start; justify-content: center;
        padding: 18px 0 18px 16px; cursor: pointer;
    }
    .ptaicb-plan-step-check input[type="checkbox"] {
        width: 18px; height: 18px; margin: 0; cursor: pointer;
        accent-color: #6c47ff;
    }

    /* Основное тело карточки */
    .ptaicb-plan-step-body { padding: 16px 16px 16px 0; }

    /* Строка заголовка */
    .ptaicb-plan-step-header { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; flex-wrap: wrap; }
    .ptaicb-plan-step-icon { width: 28px; height: 28px; background: #f0edff; color: #6c47ff; display: flex; align-items: center; justify-content: center; border-radius: 6px; flex-shrink: 0; }
    .ptaicb-plan-step-icon .dashicons { font-size: 15px !important; width: 15px; height: 15px; }
    .ptaicb-plan-step-num { font-size: 11px; font-weight: 700; color: #8c8f94; text-transform: uppercase; letter-spacing: .5px; }

    /* Бейджи */
    .ptaicb-badge { display: inline-flex; align-items: center; gap: 3px; font-size: 10px; font-weight: 600; padding: 2px 8px; border-radius: 20px; text-transform: uppercase; letter-spacing: .3px; }
    .ptaicb-badge-action-create { background: #e8f5e9; color: #2e7d32; }
    .ptaicb-badge-action-update { background: #fff3e0; color: #e65100; }
    .ptaicb-badge-priority-high   { background: #fce4ec; color: #c62828; }
    .ptaicb-badge-priority-medium { background: #fff8e1; color: #f57f17; }
    .ptaicb-badge-priority-low    { background: #e8f5e9; color: #2e7d32; }
    .ptaicb-badge-type { background: #e3f2fd; color: #1565c0; }

    /* Редактируемые поля */
    .ptaicb-plan-step-title-wrap { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
    .ptaicb-plan-step-title-input {
        font-size: 15px; font-weight: 600; color: #1d2327; border: 1px solid transparent;
        border-radius: 5px; padding: 3px 8px; background: transparent; width: 100%;
        transition: border-color .15s, background .15s;
    }
    .ptaicb-plan-step-title-input:hover { border-color: #ddd; background: #fafafa; }
    .ptaicb-plan-step-title-input:focus { border-color: #6c47ff; background: #fff; outline: none; box-shadow: 0 0 0 2px rgba(108,71,255,.12); }

    .ptaicb-plan-step-desc-input {
        font-size: 13px; color: #50575e; border: 1px solid transparent;
        border-radius: 5px; padding: 3px 8px; background: transparent; width: 100%;
        resize: vertical; min-height: 36px; font-family: inherit; line-height: 1.5;
        transition: border-color .15s, background .15s;
    }
    .ptaicb-plan-step-desc-input:hover { border-color: #ddd; background: #fafafa; }
    .ptaicb-plan-step-desc-input:focus { border-color: #6c47ff; background: #fff; outline: none; box-shadow: 0 0 0 2px rgba(108,71,255,.12); }

    /* URL-строка */
    .ptaicb-plan-step-url { display: flex; align-items: center; gap: 6px; margin-top: 8px; flex-wrap: wrap; }
    .ptaicb-plan-step-url-label { font-size: 11px; color: #8c8f94; font-weight: 600; white-space: nowrap; }
    .ptaicb-plan-step-slug-input {
        font-size: 12px; color: #1d2327; border: 1px solid #ddd; border-radius: 4px;
        padding: 2px 8px; background: #f6f7f7; font-family: monospace;
        transition: border-color .15s, background .15s; flex: 1; min-width: 120px;
    }
    .ptaicb-plan-step-slug-input:focus { border-color: #6c47ff; background: #fff; outline: none; }
    .ptaicb-plan-step-url-preview { font-size: 11px; color: #8c8f94; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 300px; }

    /* Детали (content_hints) */
    .ptaicb-plan-step-details { margin-top: 10px; padding-top: 10px; border-top: 1px solid #f0f0f1; }
    .ptaicb-plan-step-details-toggle { font-size: 12px; color: #6c47ff; cursor: pointer; background: none; border: none; padding: 0; display: inline-flex; align-items: center; gap: 4px; }
    .ptaicb-plan-step-details-toggle .dashicons { font-size: 13px !important; width: 13px; height: 13px; transition: transform .2s; }
    .ptaicb-plan-step-details-toggle.open .dashicons { transform: rotate(90deg); }
    .ptaicb-plan-step-hints { margin-top: 8px; display: none; }
    .ptaicb-plan-step-hints.visible { display: block; }
    .ptaicb-plan-step-hints ul { margin: 0; padding: 0 0 0 18px; }
    .ptaicb-plan-step-hints li { font-size: 12px; color: #50575e; margin-bottom: 3px; }
    .ptaicb-plan-step-meta { display: flex; gap: 12px; margin-top: 6px; flex-wrap: wrap; }
    .ptaicb-plan-step-meta-item { font-size: 11px; color: #8c8f94; }
    .ptaicb-plan-step-meta-item strong { color: #50575e; }

    /* Правая панель управления карточкой */
    .ptaicb-plan-step-actions { display: flex; flex-direction: column; align-items: center; justify-content: flex-start; gap: 6px; padding: 14px 14px 14px 0; }
    .ptaicb-plan-step-move { background: none; border: 1px solid #ddd; border-radius: 4px; width: 26px; height: 26px; cursor: pointer; display: flex; align-items: center; justify-content: center; color: #8c8f94; transition: all .15s; }
    .ptaicb-plan-step-move:hover { background: #f0edff; border-color: #6c47ff; color: #6c47ff; }
    .ptaicb-plan-step-move .dashicons { font-size: 14px !important; width: 14px; height: 14px; }

    /* ── Лог выполнения (фаза 3) ── */
    .ptaicb-exec-steps { display: flex; flex-direction: column; gap: 10px; margin-bottom: 20px; }
    .ptaicb-exec-step {
        display: flex; align-items: flex-start; gap: 14px; padding: 14px 18px;
        border: 1px solid #e2e4e7; border-radius: 8px; background: #fff;
        transition: border-color .2s, box-shadow .2s;
    }
    .ptaicb-exec-step.status-pending  { border-left: 4px solid #ddd; }
    .ptaicb-exec-step.status-running  { border-left: 4px solid #f0a500; background: #fffdf0; }
    .ptaicb-exec-step.status-done     { border-left: 4px solid #00a32a; background: #f0fdf4; }
    .ptaicb-exec-step.status-verified { border-left: 4px solid #6c47ff; background: #f5f3ff; }
    .ptaicb-exec-step.status-error    { border-left: 4px solid #d63638; background: #fef2f2; }
    .ptaicb-exec-step-icon { width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .status-pending  .ptaicb-exec-step-icon { background: #f0f0f1; color: #8c8f94; }
    .status-running  .ptaicb-exec-step-icon { background: #fff3cd; color: #f0a500; }
    .status-done     .ptaicb-exec-step-icon { background: #d1fae5; color: #00a32a; }
    .status-verified .ptaicb-exec-step-icon { background: #ede9ff; color: #6c47ff; }
    .status-error    .ptaicb-exec-step-icon { background: #fee2e2; color: #d63638; }
    .ptaicb-exec-step-icon .dashicons { font-size: 16px !important; width: 16px; height: 16px; }
    .ptaicb-exec-step-content { flex: 1; }
    .ptaicb-exec-step-title { font-weight: 600; font-size: 14px; color: #1d2327; margin: 0 0 3px; }
    .ptaicb-exec-step-msg { font-size: 13px; color: #50575e; margin: 0; }
    .ptaicb-exec-step-verify { font-size: 11px; color: #6c47ff; margin: 4px 0 0; display: flex; align-items: center; gap: 4px; }
    .ptaicb-exec-step-verify .dashicons { font-size: 12px !important; width: 12px; height: 12px; }
    .ptaicb-exec-step-link { margin-left: auto; flex-shrink: 0; }

    /* ── Старые стили для плана и логов (совместимость) ── */
    .ptaicb-log-item { display: flex; align-items: flex-start; gap: 12px; padding: 12px 16px; border-bottom: 1px solid #f0f0f1; font-size: 14px; color: #3c434a; }
    .ptaicb-log-item:last-child { border-bottom: none; }
    .ptaicb-log-item .dashicons { margin-top: 2px; }
    .ptaicb-log-item .dashicons-yes-alt { color: #00a32a; }
    .ptaicb-log-item .dashicons-warning { color: #d63638; }

    .ptaicb-draft-card { display: flex; justify-content: space-between; align-items: center; padding: 16px 20px; border: 1px solid #e2e4e7; border-left: 4px solid #6c47ff; border-radius: 8px; margin-bottom: 12px; background: #fff; box-shadow: 0 1px 3px rgba(0,0,0,.02); transition: box-shadow 0.2s; }
    .ptaicb-draft-card:hover { box-shadow: 0 3px 8px rgba(0,0,0,.05); }
    .ptaicb-draft-title { font-weight: 600; font-size: 15px; margin: 0; color: #1d2327; }
    .ptaicb-draft-meta { font-size: 13px; color: #646970; margin: 6px 0 0; }

    /* ── Таблица статистики токенов ── */
    .ptaicb-stats-table { width: 100%; max-width: 300px; border-collapse: collapse; margin-bottom: 8px; }
    .ptaicb-stats-table td { padding: 6px 12px; font-size: 13px; color: #50575e; border-bottom: 1px solid #f0f0f1; }
    .ptaicb-stats-table td:last-child { text-align: right; color: #1d2327; }

    /* ── Анимация спиннера ── */
    @keyframes ptaicb-spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
    .ptaicb-spin { animation: ptaicb-spin 1s linear infinite; display: inline-block; }
    </style>
    <?php
}
