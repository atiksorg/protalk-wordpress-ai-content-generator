/**
 * ProTalk AI Content Builder — admin script v3.0
 *
 * Изменения v3.0:
 *   - [v3] Интерактивные карточки плана: чекбоксы, inline-редактирование заголовка/описания/slug
 *   - [v3] Live-превью URL (siteUrl + slug) прямо в карточке
 *   - [v3] Бейджи: действие (создать/обновить), приоритет, тип (страница/запись)
 *   - [v3] Раскрываемые подробности: content_hints, аудитория, кол-во блоков
 *   - [v3] Кнопки перемещения карточек вверх/вниз
 *   - [v3] Счётчик «N из M выбрано», кнопки «Выбрать все» / «Снять все»
 *   - [v3] collectPlanFromCards() — передаёт только выбранные + отредактированные шаги
 *   - [v3] renderExecutionLog() — карточки шагов со статусом, саморефлексией, кнопкой редактирования
 *   - [v3] Кнопка «Редактировать» в WP для каждого черновика
 *
 * Изменения v2.1:
 *   - [БАГ 7] setInterval → рекурсивный setTimeout в поллинге (защита от наложения запросов)
 *   - [БАГ 3] Анализ тоже через фоновую задачу с поллингом (защита от таймаута PHP)
 *   - [БАГ 2] Файлы загружаются на сервер, текст извлекается на стороне PHP
 *
 * Изменения v2.0:
 *   - Серверные токены (вместо localStorage)
 *   - Фоновое выполнение плана через WP Cron + поллинг
 *   - Восстановление сессии после обновления страницы
 *   - XSS-защита через jQuery.text() вместо innerHTML
 */
jQuery(document).ready(function ($) {

    console.log( '%c[PTAICB] ✅ script.js v2.2 загружен', 'color:#00a32a;font-weight:bold;font-size:14px' );
    console.log( '%c[PTAICB] aipg_ajax:', 'font-weight:bold', typeof aipg_ajax !== 'undefined' ? '✅ определён' : '❌ НЕ ОПРЕДЕЛЁН' );

    /* ═══════════════════════════════════════════════════════════
       ТОКЕНЫ (серверные, не localStorage)
    ═══════════════════════════════════════════════════════════ */
    var serverTokens = ( aipg_ajax.tokens_total || 0 );

    function addTokens( count ) {
        serverTokens += ( parseInt( count, 10 ) || 0 );
        renderTokens();
    }
    function renderTokens() {
        var formatted = serverTokens.toLocaleString( 'ru-RU' );
        $( '#ptaicb-tokens-display' ).text( formatted );
        $( '#ptaicb-tokens-stat' ).text( formatted );
    }
    renderTokens();

    /* ═══════════════════════════════════════════════════════════
       МОДЕЛЬ
    ═══════════════════════════════════════════════════════════ */
    var currentModel = aipg_ajax.current_model;
    var models       = aipg_ajax.models;

    function renderModelBadge( label ) { $( '#ptaicb-model-label' ).text( label || aipg_ajax.model_label ); }
    renderModelBadge( aipg_ajax.model_label );

    var $list = $( '#ptaicb-model-list' );
    $.each( models, function ( modelId, modelLabel ) {
        var isSelected = ( modelId === currentModel );
        var $li = $( '<li>' ).attr( 'data-model', modelId ).toggleClass( 'selected', isSelected )
            .html('<span class="dashicons dashicons-yes"></span><span class="ptaicb-model-name"></span>');
        $li.find( '.ptaicb-model-name' ).text( modelLabel );
        $list.append( $li );
    } );

    $( '#ptaicb-gear-btn' ).on( 'click', function () {
        $( '#ptaicb-model-dropdown' ).slideToggle( 150 );
        $( this ).toggleClass( 'active' );
    } );

    $list.on( 'click', 'li', function () {
        var $li = $( this );
        var modelId = $li.data( 'model' );
        if ( modelId === currentModel ) return;

        var $saving = $( '<span class="ptaicb-model-saving">Сохранение…</span>' );
        $li.append( $saving );

        $.ajax( {
            url: aipg_ajax.ajax_url, type: 'POST',
            data: { action: 'aipg_save_model', security: aipg_ajax.settings_nonce, model: modelId },
            success: function ( response ) {
                $saving.remove();
                if ( response.success ) {
                    currentModel = response.data.model;
                    $list.find( 'li' ).removeClass( 'selected' );
                    $li.addClass( 'selected' );
                    renderModelBadge( response.data.label );
                } else { alert( 'Ошибка: ' + response.data.message ); }
            },
            error: function () { $saving.remove(); alert( 'Ошибка соединения.' ); }
        } );
    } );

    /* ═══════════════════════════════════════════════════════════
       СОСТОЯНИЕ АГЕНТА
    ═══════════════════════════════════════════════════════════ */
    var currentPlan    = null;
    var currentSummary = '';
    var currentDrafts  = [];
    var selectedFiles  = [];
    var pollingTimer   = null;
    var pollingActive  = false; // [БАГ 7] Флаг для предотвращения наложения запросов

    /* ═══════════════════════════════════════════════════════════
       ВОССТАНОВЛЕНИЕ СЕССИИ
    ═══════════════════════════════════════════════════════════ */
    function restoreSession() {
        // Восстановление актуально только на странице генератора (фазы 1/2/3 есть только там)
        if ( $( '#ptaicb-phase-1' ).length === 0 ) return;

        var session = aipg_ajax.session;
        if ( ! session ) return;

        var phase = parseInt( session.phase, 10 ) || 0;

        if ( phase === 2 && session.plan && session.plan.length > 0 ) {
            // Восстанавливаем фазу 2: план составлен, ожидает утверждения
            currentPlan    = session.plan;
            currentSummary = session.summary || '';
            $( '#raw_data' ).val( session.raw_data || '' );
            renderPlan( currentPlan, currentSummary );
            $( '#ptaicb-phase-1' ).hide();
            $( '#ptaicb-phase-2' ).show();
        } else if ( phase === 3 && session.drafts && session.drafts.length > 0 ) {
            // Восстанавливаем фазу 3: черновики созданы
            currentDrafts = session.drafts;
            $( '#raw_data' ).val( session.raw_data || '' );
            renderExecutionLog( [], currentDrafts );
            $( '#ptaicb-phase-1' ).hide();
            $( '#ptaicb-phase-3' ).show();
            $( '#aipg-publish-btn' ).show();
            $( '#aipg-reset-btn' ).show();
        } else if ( session.task_id ) {
            // Фоновая задача ещё выполняется — запускаем поллинг
            $( '#raw_data' ).val( session.raw_data || '' );
            $( '#ptaicb-phase-1' ).hide();
            $( '#ptaicb-phase-3' ).slideDown();
            startPolling( session.task_id );
        }
    }
    restoreSession();

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ФАЗА 1: АНАЛИЗ (фоновое выполнение)
    ═══════════════════════════════════════════════════════════ */

    // Drag & Drop логика
    var $dropZone = $( '#ptaicb-file-upload-zone' );
    var $fileInput = $( '#ptaicb-files' );
    var $fileList = $( '#ptaicb-file-list' );

    $dropZone.on( 'click', function() { $fileInput.click(); } );

    $dropZone.on( 'dragover dragenter', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $(this).addClass('dragover');
    });

    $dropZone.on( 'dragleave dragend drop', function(e) {
        e.preventDefault();
        e.stopPropagation();
        $(this).removeClass('dragover');
    });

    $dropZone.on( 'drop', function(e) {
        var files = e.originalEvent.dataTransfer.files;
        handleFiles(files);
    });

    $fileInput.on( 'change', function() {
        handleFiles(this.files);
        this.value = ''; // сброс
    });

    function handleFiles(files) {
        $.each(files, function(i, file) {
            selectedFiles.push(file);
            renderFileList();
        });
    }

    function renderFileList() {
        $fileList.empty();
        $.each(selectedFiles, function(i, file) {
            var $item = $('<div class="ptaicb-file-item"></div>');
            var $name = $('<div class="ptaicb-file-item-name"><span class="dashicons dashicons-media-default"></span> </div>');
            $name.append( document.createTextNode( file.name ) );
            var $remove = $('<button type="button" class="ptaicb-file-item-remove" title="Удалить"><span class="dashicons dashicons-no-alt"></span></button>');
            
            $remove.on('click', function() {
                selectedFiles.splice(i, 1);
                renderFileList();
            });

            $item.append($name).append($remove);
            $fileList.append($item);
        });
    }

    $( '#aipg-agent-form' ).on( 'submit', function ( e ) {
        e.preventDefault();
        var $btn   = $( '#aipg-analyze-btn' );
        var $error = $( '#aipg-analyze-error' );
        var rawData = $( '#raw_data' ).val().trim();

        if ( ! rawData && selectedFiles.length === 0 ) {
            showResult( $error, 'error', 'Введите данные для анализа или прикрепите файлы.' );
            return;
        }

        $error.hide();
        $btn.prop( 'disabled', true ).html('<span class="dashicons dashicons-update ptaicb-spin"></span>&nbsp;Анализ сайта и составление плана…');

        var formData = new FormData();
        formData.append('action', 'aipg_agent_analyze');
        formData.append('security', aipg_ajax.agent_nonce);
        formData.append('raw_data', rawData);
        
        $.each(selectedFiles, function(i, file) {
            formData.append('ptaicb_files[]', file);
        });

        $.ajax( {
            url: aipg_ajax.ajax_url, 
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function ( response ) {
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-search"></span>&nbsp;Анализировать и составить план');
                if ( response.success ) {
                    // [БАГ 3] Анализ теперь фоновый — переключаемся на фазу 3 с прогресс-баром
                    selectedFiles = []; // Очищаем файлы после успешной загрузки
                    renderFileList();
                    $( '#ptaicb-phase-1' ).slideUp();
                    $( '#ptaicb-phase-3' ).slideDown();
                    startPolling( response.data.task_id );
                } else {
                    showResult( $error, 'error', '<strong>Ошибка:</strong> ' + escapeHtml( response.data.message ) );
                }
            },
            error: function () {
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-search"></span>&nbsp;Анализировать и составить план');
                showResult( $error, 'error', 'Ошибка соединения с сервером.' );
            }
        } );
    } );

    /* ═══════════════════════════════════════════════════════════
       РЕНДЕР ИНТЕРАКТИВНОГО ПЛАНА (Фаза 2)
    ═══════════════════════════════════════════════════════════ */

    var siteUrl = ( aipg_ajax.site_url || '' ).replace( /\/$/, '' );

    function renderPlan( plan, summary ) {
        $( '#ptaicb-plan-summary' ).html( '<strong>Резюме:</strong> ' + escapeHtml( summary ) );
        var $container = $( '#ptaicb-plan-container' ).empty();

        $( '#ptaicb-total-num' ).text( plan.length );
        updateSelectedCount();

        $.each( plan, function ( i, step ) {
            var icon      = step.icon      || 'dashicons-admin-page';
            var action    = step.action    || 'create';
            var priority  = step.priority  || 'medium';
            var postType  = step.post_type || 'page';
            var slug      = step.slug      || '';
            var hints     = step.content_hints || [];
            var audience  = step.target_audience || '';
            var sections  = step.estimated_sections || '';

            // Бейджи
            var actionLabel   = action === 'create' ? 'Создать' : 'Обновить';
            var actionClass   = 'ptaicb-badge-action-' + action;
            var priorityLabel = { high: '🔴 Высокий', medium: '🟡 Средний', low: '🟢 Низкий' }[ priority ] || priority;
            var priorityClass = 'ptaicb-badge-priority-' + priority;
            var typeLabel     = postType === 'post' ? 'Запись' : 'Страница';

            // Строим карточку
            var $card = $( '<div class="ptaicb-plan-step is-selected" data-step-index="' + i + '"></div>' );

            // Чекбокс
            var $check = $( '<div class="ptaicb-plan-step-check"></div>' );
            var $cb = $( '<input type="checkbox" checked>' );
            $check.append( $cb );

            // Тело карточки
            var $body = $( '<div class="ptaicb-plan-step-body"></div>' );

            // Шапка: иконка + номер + бейджи
            var $header = $( '<div class="ptaicb-plan-step-header"></div>' );
            var $iconEl = $( '<div class="ptaicb-plan-step-icon"><span class="dashicons ' + escapeAttr( icon ) + '"></span></div>' );
            var $num    = $( '<span class="ptaicb-plan-step-num"></span>' ).text( 'Шаг ' + step.step );
            var $badgeAction   = $( '<span class="ptaicb-badge ' + actionClass + '"></span>' ).text( actionLabel );
            var $badgePriority = $( '<span class="ptaicb-badge ' + priorityClass + '"></span>' ).text( priorityLabel );
            var $badgeType     = $( '<span class="ptaicb-badge ptaicb-badge-type"></span>' ).text( typeLabel );
            $header.append( $iconEl, $num, $badgeAction, $badgePriority, $badgeType );

            // Редактируемый заголовок
            var $titleWrap = $( '<div class="ptaicb-plan-step-title-wrap"></div>' );
            var $titleInput = $( '<input type="text" class="ptaicb-plan-step-title-input">' )
                .val( step.title )
                .attr( 'placeholder', 'Заголовок страницы' );
            $titleWrap.append( $titleInput );

            // Редактируемое описание
            var $descInput = $( '<textarea class="ptaicb-plan-step-desc-input" rows="2"></textarea>' )
                .val( step.description )
                .attr( 'placeholder', 'Описание задачи…' );

            // URL-строка со slug
            var $urlRow = $( '<div class="ptaicb-plan-step-url"></div>' );
            var $urlLabel = $( '<span class="ptaicb-plan-step-url-label">URL:</span>' );
            var $slugInput = $( '<input type="text" class="ptaicb-plan-step-slug-input">' )
                .val( slug )
                .attr( 'placeholder', 'url-slug' );
            var $urlPreview = $( '<span class="ptaicb-plan-step-url-preview"></span>' );
            $urlRow.append( $urlLabel, $slugInput, $urlPreview );

            // Обновляем превью URL при вводе
            function updateUrlPreview() {
                var s = $slugInput.val().trim();
                $urlPreview.text( s ? siteUrl + '/' + s + '/' : '' );
            }
            $slugInput.on( 'input', updateUrlPreview );
            updateUrlPreview();

            // Детали: content_hints + мета
            var $details = $( '<div class="ptaicb-plan-step-details"></div>' );
            var $toggle  = $( '<button type="button" class="ptaicb-plan-step-details-toggle"><span class="dashicons dashicons-arrow-right-alt2"></span> Подробности</button>' );
            var $hintsWrap = $( '<div class="ptaicb-plan-step-hints"></div>' );

            if ( hints.length > 0 ) {
                var $ul = $( '<ul></ul>' );
                $.each( hints, function ( hi, hint ) {
                    $ul.append( $( '<li></li>' ).text( hint ) );
                } );
                $hintsWrap.append( $ul );
            }

            var $meta = $( '<div class="ptaicb-plan-step-meta"></div>' );
            if ( audience ) {
                $meta.append( $( '<span class="ptaicb-plan-step-meta-item"></span>' )
                    .html( '<strong>Аудитория:</strong> ' ).append( document.createTextNode( audience ) ) );
            }
            if ( sections ) {
                $meta.append( $( '<span class="ptaicb-plan-step-meta-item"></span>' )
                    .html( '<strong>Блоков ~</strong> ' + escapeHtml( String( sections ) ) ) );
            }
            $hintsWrap.append( $meta );

            $toggle.on( 'click', function () {
                $toggle.toggleClass( 'open' );
                $hintsWrap.toggleClass( 'visible' );
            } );

            $details.append( $toggle, $hintsWrap );

            $body.append( $header, $titleWrap, $descInput, $urlRow, $details );

            // Правая панель: кнопки перемещения
            var $actions = $( '<div class="ptaicb-plan-step-actions"></div>' );
            var $moveUp   = $( '<button type="button" class="ptaicb-plan-step-move" title="Вверх"><span class="dashicons dashicons-arrow-up-alt2"></span></button>' );
            var $moveDown = $( '<button type="button" class="ptaicb-plan-step-move" title="Вниз"><span class="dashicons dashicons-arrow-down-alt2"></span></button>' );
            $actions.append( $moveUp, $moveDown );

            $card.append( $check, $body, $actions );
            $container.append( $card );

            // ── Логика чекбокса ──
            $cb.on( 'change', function () {
                $card.toggleClass( 'is-selected', $cb.prop( 'checked' ) );
                $card.toggleClass( 'is-excluded', ! $cb.prop( 'checked' ) );
                updateSelectedCount();
            } );

            // ── Перемещение карточек ──
            $moveUp.on( 'click', function () {
                var $prev = $card.prev( '.ptaicb-plan-step' );
                if ( $prev.length ) { $card.insertBefore( $prev ); renumberSteps(); }
            } );
            $moveDown.on( 'click', function () {
                var $next = $card.next( '.ptaicb-plan-step' );
                if ( $next.length ) { $card.insertAfter( $next ); renumberSteps(); }
            } );
        } );

        updateSelectedCount();
    }

    function renumberSteps() {
        $( '#ptaicb-plan-container .ptaicb-plan-step' ).each( function ( i ) {
            $( this ).find( '.ptaicb-plan-step-num' ).text( 'Шаг ' + ( i + 1 ) );
            $( this ).attr( 'data-step-index', i );
        } );
    }

    function updateSelectedCount() {
        var total    = $( '#ptaicb-plan-container .ptaicb-plan-step' ).length;
        var selected = $( '#ptaicb-plan-container .ptaicb-plan-step.is-selected' ).length;
        $( '#ptaicb-selected-num' ).text( selected );
        $( '#ptaicb-total-num' ).text( total );
    }

    /** Собрать актуальный план из карточек (с учётом редактирования пользователем) */
    function collectPlanFromCards() {
        var result = [];
        $( '#ptaicb-plan-container .ptaicb-plan-step.is-selected' ).each( function ( i ) {
            var $card = $( this );
            var origIdx = parseInt( $card.attr( 'data-step-index' ), 10 );
            var origStep = currentPlan[ origIdx ] || {};

            result.push( $.extend( {}, origStep, {
                step:        i + 1,
                title:       $card.find( '.ptaicb-plan-step-title-input' ).val().trim(),
                description: $card.find( '.ptaicb-plan-step-desc-input' ).val().trim(),
                slug:        $card.find( '.ptaicb-plan-step-slug-input' ).val().trim(),
            } ) );
        } );
        return result;
    }

    // Кнопки «Выбрать все» / «Снять все»
    $( '#ptaicb-select-all-btn' ).on( 'click', function () {
        $( '#ptaicb-plan-container .ptaicb-plan-step' ).each( function () {
            $( this ).addClass( 'is-selected' ).removeClass( 'is-excluded' );
            $( this ).find( 'input[type="checkbox"]' ).prop( 'checked', true );
        } );
        updateSelectedCount();
    } );

    $( '#ptaicb-deselect-all-btn' ).on( 'click', function () {
        $( '#ptaicb-plan-container .ptaicb-plan-step' ).each( function () {
            $( this ).removeClass( 'is-selected' ).addClass( 'is-excluded' );
            $( this ).find( 'input[type="checkbox"]' ).prop( 'checked', false );
        } );
        updateSelectedCount();
    } );

    $( '#aipg-cancel-plan-btn' ).on( 'click', function () {
        currentPlan = null;
        currentSummary = '';
        $( '#ptaicb-phase-2' ).slideUp();
        $( '#ptaicb-phase-1' ).slideDown();
    } );

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ФАЗА 2: ВЫПОЛНЕНИЕ (фоновое через non-blocking HTTP)
    ═══════════════════════════════════════════════════════════ */
    $( '#aipg-execute-btn' ).on( 'click', function () {
        var $btn   = $( this );
        var $error = $( '#aipg-execute-error' );
        var rawData = $( '#raw_data' ).val().trim();

        // Собираем только выбранные и отредактированные шаги
        var planToExecute = collectPlanFromCards();

        if ( planToExecute.length === 0 ) {
            $( '#ptaicb-execute-hint' ).show();
            setTimeout( function () { $( '#ptaicb-execute-hint' ).fadeOut(); }, 3000 );
            return;
        }

        $error.hide();
        $( '#ptaicb-execute-hint' ).hide();
        $btn.prop( 'disabled', true ).html('<span class="dashicons dashicons-update ptaicb-spin"></span>&nbsp;Запуск выполнения…');
        $( '#aipg-cancel-plan-btn' ).prop( 'disabled', true );

        $.ajax( {
            url: aipg_ajax.ajax_url, type: 'POST',
            data: {
                action: 'aipg_agent_execute',
                security: aipg_ajax.agent_nonce,
                raw_data: rawData,
                plan: JSON.stringify( planToExecute ),
                summary: currentSummary
            },
            success: function ( response ) {
                if ( response.success ) {
                    // Задача поставлена в очередь — переключаемся на фазу 3 с прогресс-баром
                    $( '#ptaicb-phase-2' ).slideUp();
                    $( '#ptaicb-phase-3' ).slideDown();
                    startPolling( response.data.task_id );
                } else {
                    $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-yes-alt"></span>&nbsp;Утвердить и выполнить выбранные');
                    $( '#aipg-cancel-plan-btn' ).prop( 'disabled', false );
                    showResult( $error, 'error', '<strong>Ошибка:</strong> ' + escapeHtml( response.data.message ) );
                }
            },
            error: function () {
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-yes-alt"></span>&nbsp;Утвердить и выполнить выбранные');
                $( '#aipg-cancel-plan-btn' ).prop( 'disabled', false );
                showResult( $error, 'error', 'Ошибка соединения с сервером.' );
            }
        } );
    } );

    /* ═══════════════════════════════════════════════════════════
       ПОЛЛИНГ СТАТУСА ФОНОВОЙ ЗАДАЧИ
       [БАГ 7 ИСПРАВЛЕН] Рекурсивный setTimeout вместо setInterval.
       Следующий запрос отправляется ТОЛЬКО после получения ответа
       от предыдущего — защита от наложения AJAX-запросов.
    ═══════════════════════════════════════════════════════════ */
    function startPolling( taskId ) {
        var $progressWrap = $( '#ptaicb-progress-wrap' ).show();
        var $progressFill = $( '#ptaicb-progress-fill' ).css( 'width', '0%' );
        var $progressMsg  = $( '#ptaicb-progress-msg' ).text( 'Ожидание запуска фоновой задачи…' );
        var $logContainer = $( '#ptaicb-log-container' ).empty();
        var $draftsContainer = $( '#ptaicb-drafts-container' ).empty();
        $( '#aipg-publish-btn' ).hide();
        $( '#aipg-reset-btn' ).hide();

        // Останавливаем предыдущий поллинг если был
        stopPolling();

        // [БАГ 7] Устанавливаем флаг активности
        pollingActive = true;

        // Рекурсивная функция поллинга
        function poll() {
            if ( ! pollingActive ) return; // Поллинг остановлен

            $.ajax( {
                url: aipg_ajax.ajax_url, type: 'POST',
                data: {
                    action: 'aipg_task_status',
                    security: aipg_ajax.agent_nonce,
                    task_id: taskId
                },
                success: function ( response ) {
                    if ( ! pollingActive ) return; // Проверяем ещё раз после ответа

                    if ( ! response.success ) {
                        // Задача не найдена — останавливаем поллинг
                        stopPolling();
                        $progressMsg.text( 'Задача не найдена или истёк срок действия.' );
                        $( '#aipg-reset-btn' ).show();
                        return;
                    }

                    var data = response.data;

                    // Обновляем прогресс-бар
                    $progressFill.css( 'width', Math.min( 95, data.progress || 0 ) + '%' );
                    $progressMsg.text( data.progress_msg || 'Обработка…' );

                    if ( data.status === 'completed' && data.result ) {
                        // Задача выполнена!
                        stopPolling();
                        $progressFill.css( 'width', '100%' );
                        $progressMsg.text( 'Выполнение завершено!' );

                        if ( data.result.usage ) addTokens( data.result.usage.total_tokens );

                        // [БАГ 3] Разделяем обработку: анализ vs выполнение
                        if ( data.type === 'analyze' && data.result.plan ) {
                            // Анализ завершён — показываем план для утверждения
                            currentPlan    = data.result.plan;
                            currentSummary = data.result.summary || '';
                            renderPlan( currentPlan, currentSummary );
                            $( '#ptaicb-phase-3' ).slideUp();
                            $( '#ptaicb-phase-2' ).slideDown();
                        } else {
                            // Выполнение завершено — показываем черновики
                            currentDrafts = data.result.drafts || [];
                            renderExecutionLog( data.result.log || [], currentDrafts );

                            // Показываем кнопки публикации
                            if ( currentDrafts.length > 0 ) {
                                $( '#aipg-publish-btn' ).show();
                            }
                            $( '#aipg-reset-btn' ).show();
                        }

                        // Скрываем прогресс-бар через секунду
                        setTimeout( function () { $progressWrap.slideUp(); }, 1500 );
                    } else if ( data.status === 'failed' ) {
                        // Ошибка выполнения
                        stopPolling();
                        $progressFill.css( 'width', '100%' ).css( 'background', '#d63638' );
                        $progressMsg.text( 'Ошибка: ' + ( data.error || 'Неизвестная ошибка' ) );
                        $( '#aipg-reset-btn' ).show();
                    } else {
                        // pending / running — планируем следующий запрос через 2 секунды
                        pollingTimer = setTimeout( poll, 2000 );
                    }
                },
                error: function () {
                    // Сетевая ошибка — пробуем ещё раз через 3 секунды
                    if ( pollingActive ) {
                        pollingTimer = setTimeout( poll, 3000 );
                    }
                }
            } );
        }

        // Запускаем первый запрос сразу
        poll();
    }

    function stopPolling() {
        pollingActive = false;
        if ( pollingTimer ) {
            clearTimeout( pollingTimer );
            pollingTimer = null;
        }
    }

    /**
     * Рендер лога выполнения (фаза 3).
     * Показывает карточки по каждому шагу с иконкой статуса,
     * заметками о саморефлексии (verified / verification_notes)
     * и кнопкой предпросмотра черновика.
     */
    function renderExecutionLog( log, drafts ) {
        var $logContainer = $( '#ptaicb-log-container' ).empty();

        if ( log.length > 0 ) {
            var $steps = $( '<div class="ptaicb-exec-steps"></div>' );

            $.each( log, function ( i, item ) {
                var status = item.status || 'done';
                // Если шаг проверен агентом — особый статус
                if ( status === 'done' && item.verified ) { status = 'verified'; }

                var iconMap = {
                    pending:  'dashicons-clock',
                    running:  'dashicons-update ptaicb-spin',
                    done:     'dashicons-yes-alt',
                    verified: 'dashicons-shield-alt',
                    error:    'dashicons-warning'
                };
                var icon = iconMap[ status ] || 'dashicons-yes-alt';

                var $step = $( '<div class="ptaicb-exec-step status-' + escapeAttr( status ) + '"></div>' );

                // Иконка статуса
                var $iconWrap = $( '<div class="ptaicb-exec-step-icon"></div>' );
                $iconWrap.html( '<span class="dashicons ' + icon + '"></span>' );

                // Контент
                var $content = $( '<div class="ptaicb-exec-step-content"></div>' );
                var $title = $( '<p class="ptaicb-exec-step-title"></p>' )
                    .text( 'Шаг ' + item.step + ': ' + ( item.title || '' ) );
                var $msg = $( '<p class="ptaicb-exec-step-msg"></p>' ).text( item.message || '' );
                $content.append( $title, $msg );

                // Заметка о саморефлексии
                if ( item.verified && item.verification_notes ) {
                    var $verify = $( '<p class="ptaicb-exec-step-verify"></p>' );
                    $verify.html( '<span class="dashicons dashicons-shield-alt"></span>' );
                    $verify.append( document.createTextNode( ' Проверено: ' + item.verification_notes ) );
                    $content.append( $verify );
                }

                // Кнопка предпросмотра (если есть post_id)
                var $linkWrap = $( '<div class="ptaicb-exec-step-link"></div>' );
                if ( item.preview_url ) {
                    var $previewBtn = $( '<a target="_blank" class="button button-secondary" style="font-size:12px;padding:3px 10px;"></a>' );
                    $previewBtn.attr( 'href', item.preview_url );
                    $previewBtn.html( 'Просмотр <span class="dashicons dashicons-external" style="margin-top:3px;font-size:13px;width:13px;height:13px;"></span>' );
                    $linkWrap.append( $previewBtn );
                }

                $step.append( $iconWrap, $content, $linkWrap );
                $steps.append( $step );
            } );

            $logContainer.append( $steps );
        }

        // Блок черновиков
        var $draftsContainer = $( '#ptaicb-drafts-container' ).empty();
        if ( drafts.length > 0 ) {
            var $h3 = $( '<h3 style="margin:0 0 12px; font-size:15px;"></h3>' ).text( 'Созданные черновики (' + drafts.length + '):' );
            $draftsContainer.append( $h3 );

            $.each( drafts, function ( i, draft ) {
                var $card = $( '<div class="ptaicb-draft-card"></div>' );

                var $left = $( '<div></div>' );
                $left.append( $( '<h4 class="ptaicb-draft-title"></h4>' ).text( draft.title ) );

                var metaText = 'ID: ' + draft.post_id + ' | Статус: Черновик';
                if ( draft.step ) { metaText += ' | Шаг ' + draft.step; }
                $left.append( $( '<p class="ptaicb-draft-meta"></p>' ).text( metaText ) );

                var $right = $( '<div style="display:flex;gap:8px;flex-wrap:wrap;"></div>' );

                // Кнопка предпросмотра
                var $previewLink = $( '<a target="_blank" class="button button-secondary"></a>' );
                $previewLink.attr( 'href', draft.preview_url );
                $previewLink.html( 'Предпросмотр <span class="dashicons dashicons-external" style="margin-top:4px;"></span>' );
                $right.append( $previewLink );

                // Кнопка редактирования в WP
                var $editLink = $( '<a target="_blank" class="button button-secondary"></a>' );
                $editLink.attr( 'href', '/wp-admin/post.php?post=' + draft.post_id + '&action=edit' );
                $editLink.html( '<span class="dashicons dashicons-edit" style="margin-top:4px;"></span> Редактировать' );
                $right.append( $editLink );

                $card.append( $left, $right );
                $draftsContainer.append( $card );
            } );
        } else if ( log.length > 0 ) {
            // Лог есть, но черновиков нет — что-то пошло не так
            $draftsContainer.append(
                $( '<div class="ptaicb-result is-error" style="margin-top:0;"></div>' )
                    .text( 'Черновики не были созданы. Проверьте лог выполнения выше.' )
            );
        }
    }

    /* ═══════════════════════════════════════════════════════════
       АГЕНТ — ФАЗА 3: ПУБЛИКАЦИЯ
    ═══════════════════════════════════════════════════════════ */
    $( '#aipg-publish-btn' ).on( 'click', function () {
        if ( currentDrafts.length === 0 ) {
            alert('Нет черновиков для публикации.');
            return;
        }

        var $btn = $( this );
        var $res = $( '#aipg-publish-result' );
        var postIds = currentDrafts.map( function(d) { return d.post_id; } );

        $res.hide();
        $btn.prop( 'disabled', true ).html('<span class="dashicons dashicons-update ptaicb-spin"></span>&nbsp;Публикация…');
        $( '#aipg-reset-btn' ).prop( 'disabled', true );

        $.ajax( {
            url: aipg_ajax.ajax_url, type: 'POST',
            data: {
                action: 'aipg_agent_publish',
                security: aipg_ajax.agent_nonce,
                post_ids: JSON.stringify( postIds )
            },
            success: function ( response ) {
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-megaphone"></span>&nbsp;Опубликовать всё');
                $( '#aipg-reset-btn' ).prop( 'disabled', false );

                if ( response.success ) {
                    var html = '<strong>Успешно опубликовано:</strong><ul>';
                    $.each( response.data.published, function(i, p) {
                        html += '<li><a href="' + escapeAttr( p.url ) + '" target="_blank">' + escapeHtml( p.title ) + '</a></li>';
                    });
                    html += '</ul>';
                    if ( response.data.errors && response.data.errors.length > 0 ) {
                        html += '<br><strong>Ошибки:</strong><ul>';
                        $.each( response.data.errors, function(i, e) {
                            html += '<li>ID ' + escapeHtml( String( e.post_id ) ) + ': ' + escapeHtml( e.error ) + '</li>';
                        });
                        html += '</ul>';
                    }
                    showResult( $res, 'success', html );
                    $btn.hide(); // Скрываем кнопку после успеха
                } else {
                    showResult( $res, 'error', '<strong>Ошибка:</strong> ' + escapeHtml( response.data.message ) );
                }
            },
            error: function () {
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-megaphone"></span>&nbsp;Опубликовать всё');
                $( '#aipg-reset-btn' ).prop( 'disabled', false );
                showResult( $res, 'error', 'Ошибка соединения с сервером.' );
            }
        } );
    } );

    $( '#aipg-reset-btn' ).on( 'click', function () {
        // Останавливаем поллинг если активен
        stopPolling();

        // Сброс всего UI в начальное состояние
        $( '#raw_data' ).val('');
        $( '#ptaicb-phase-3' ).slideUp();
        $( '#ptaicb-phase-1' ).slideDown();
        $( '#aipg-publish-result' ).hide();
        $( '#aipg-publish-btn' ).show();
        $( '#ptaicb-progress-wrap' ).hide();
        $( '#ptaicb-progress-fill' ).css( 'width', '0%' ).css( 'background', '' );
        currentPlan = null;
        currentDrafts = [];
        selectedFiles = [];
        renderFileList();
    } );

    /* ═══════════════════════════════════════════════════════════
       НАСТРОЙКИ
    ═══════════════════════════════════════════════════════════ */

    // [БАГ 2 ИСПРАВЛЕН] Флаг: идёт ли прямо сейчас сохранение настроек.
    // Защищает от race condition: loadSettingsViaAjax не должен перезаписывать
    // поля пустыми/старыми значениями пока пользователь сохраняет новые.
    var isSavingSettings = false;

    // Загружаем настройки через AJAX, а не из PHP-рендера.
    // Это обходит серверный кэш страниц (WP Rocket, LiteSpeed Cache и т.д.),
    // который может отдавать устаревший HTML.
    function loadSettingsViaAjax() {
        var $botId     = $( '#ptaicb-bot-id' );
        var $botToken  = $( '#ptaicb-bot-token' );
        var $userEmail = $( '#ptaicb-user-email' );

        // Если мы не на странице настроек — ничего не делаем
        if ( $botId.length === 0 ) return;

        // [БАГ 2] Не перезаписываем поля если идёт сохранение
        if ( isSavingSettings ) return;

        $.ajax( {
            url: aipg_ajax.ajax_url,
            type: 'POST',
            data: {
                action: 'aipg_get_settings',
                security: aipg_ajax.settings_nonce
            },
            success: function ( response ) {
                // [БАГ 2] Повторная проверка: вдруг сохранение началось пока летел запрос
                if ( isSavingSettings ) return;
                if ( response.success && response.data ) {
                    $botId.val( response.data.bot_id || '' );
                    $botToken.val( response.data.bot_token || '' );
                    $userEmail.val( response.data.user_email || '' );
                }
            }
        } );
    }
    loadSettingsViaAjax();

    $( '#ptaicb-settings-form' ).on( 'submit', function ( e ) {
        e.preventDefault();
        e.stopPropagation();

        var $btn = $( '#ptaicb-save-btn' );
        var $res = $( '#ptaicb-settings-result' );

        // Читаем значения ДО отправки — они точно актуальны
        var botId     = $( '#ptaicb-bot-id' ).val().trim();
        var botToken  = $( '#ptaicb-bot-token' ).val().trim();
        var userEmail = $( '#ptaicb-user-email' ).val().trim();

        // ═══════════════════════════════════════════════════════════
        // КОНСОЛЬ: полный лог перед отправкой
        // ═══════════════════════════════════════════════════════════
        console.group( '%c[PTAICB] 💾 СОХРАНЕНИЕ НАСТРОЕК — НАЧАЛО', 'color:#6c47ff;font-weight:bold;font-size:14px' );
        console.log( '%c⏱ Время:', 'font-weight:bold', new Date().toISOString() );
        console.log( '%c📋 Значения из полей формы:', 'font-weight:bold', {
            bot_id:     botId,
            bot_token:  botToken ? botToken.substring( 0, 8 ) + '...' + botToken.substring( botToken.length - 4 ) : '(пусто)',
            bot_token_full_length: botToken.length,
            user_email: userEmail
        } );
        console.log( '%c🔑 aipg_ajax.settings_nonce:', 'font-weight:bold', aipg_ajax.settings_nonce ? aipg_ajax.settings_nonce.substring( 0, 12 ) + '...' : '(ПУСТО!)' );
        console.log( '%c🌐 AJAX URL:', 'font-weight:bold', aipg_ajax.ajax_url );
        console.groupEnd();

        $res.hide();
        // [БАГ 2] Блокируем loadSettingsViaAjax на время сохранения
        isSavingSettings = true;
        $btn.prop( 'disabled', true ).html('<span class="dashicons dashicons-update ptaicb-spin"></span>&nbsp;Сохранение…');

        var ajaxData = {
            action: 'aipg_save_settings', security: aipg_ajax.settings_nonce,
            bot_id:     botId,
            bot_token:  botToken,
            user_email: userEmail
        };

        console.log( '%c[PTAICB] 📤 Отправка AJAX-запроса...', 'color:#6c47ff;font-weight:bold' );
        console.table( ajaxData );

        $.ajax( {
            url: aipg_ajax.ajax_url, type: 'POST',
            data: ajaxData,
            success: function ( response ) {
                // ═══════════════════════════════════════════════════════════
                // КОНСОЛЬ: полный лог ответа сервера
                // ═══════════════════════════════════════════════════════════
                console.group( '%c[PTAICB] ✅ AJAX ОТВЕТ ПОЛУЧЕН', 'color:#00a32a;font-weight:bold;font-size:14px' );
                console.log( '%c⏱ Время ответа:', 'font-weight:bold', new Date().toISOString() );
                console.log( '%cresponse.success:', 'font-weight:bold', response.success );
                console.log( '%ctypeof response:', 'font-weight:bold', typeof response );
                console.log( '%cПолный response:', 'font-weight:bold', response );
                console.log( '%cresponse.data:', 'font-weight:bold', response.data );

                if ( response.data && response.data.diag ) {
                    console.group( '%c[PTAICB] 🔍 ДИАГНОСТИКА СЕРВЕРА', 'color:#6c47ff;font-weight:bold' );
                    var d = response.data.diag;

                    console.log( '%c── $_POST сырой дамп ──', 'font-weight:bold' );
                    console.table( d.raw_post_dump );

                    console.log( '%c── Обработка bot_id ──', 'font-weight:bold' );
                    console.log( '  raw:        ', d.bot_id_raw );
                    console.log( '  unslashed:  ', d.bot_id_unslashed );
                    console.log( '  sanitized:  ', d.bot_id_sanitized );
                    console.log( '  изменено sanitize?', d.bot_id_changed_by_sanitize );

                    console.log( '%c── Обработка bot_token ──', 'font-weight:bold' );
                    console.log( '  raw:        ', d.bot_token_raw ? d.bot_token_raw.substring(0,8) + '...' : '(пусто)' );
                    console.log( '  unslashed:  ', d.bot_token_unslashed ? d.bot_token_unslashed.substring(0,8) + '...' : '(пусто)' );
                    console.log( '  sanitized:  ', d.bot_token_sanitized ? d.bot_token_sanitized.substring(0,8) + '...' : '(пусто)' );
                    console.log( '  изменено sanitize?', d.bot_token_changed_by_sanitize );

                    console.log( '%c── Обработка user_email ──', 'font-weight:bold' );
                    console.log( '  raw:        ', d.user_email_raw );
                    console.log( '  unslashed:  ', d.user_email_unslashed );
                    console.log( '  sanitized:  ', d.user_email_sanitized );
                    console.log( '  изменено sanitize?', d.user_email_changed_by_sanitize );

                    console.log( '%c── Файловая система ──', 'font-weight:bold' );
                    console.log( '  файл:       ', d.file_path );
                    console.log( '  существует: ', d.file_exists );
                    console.log( '  writable:   ', d.is_writable );
                    console.log( '  права:      ', d.file_perms );
                    console.log( '  владелец:   ', d.file_owner );
                    console.log( '  папка:      ', d.dir_path );
                    console.log( '  dir writable:', d.dir_writable );
                    console.log( '  dir права:  ', d.dir_perms );
                    console.log( '  dir владелец:', d.dir_owner );
                    console.log( '  PHP user:   ', d.php_user );

                    console.log( '%c── Запись в файл ──', 'font-weight:bold' );
                    console.log( '  JSON для записи:', d.json_to_write_preview );
                    console.log( '  JSON длина:     ', d.json_to_write_len, 'байт' );
                    console.log( '  Результат записи:', d.write_result );

                    console.log( '%c── Чтение обратно ──', 'font-weight:bold' );
                    console.log( '  bot_id:     ', d.read_back_bot_id );
                    console.log( '  bot_token:  ', d.read_back_bot_token, '(' + d.read_back_token_len + ' символов)' );
                    console.log( '  user_email: ', d.read_back_user_email );
                    console.log( '  размер файла:', d.file_size_after, 'байт' );

                    console.log( '%c── Сырое содержимое файла ──', 'font-weight:bold' );
                    console.log( d.raw_file_content );

                    console.groupEnd();
                }

                console.groupEnd(); // закрываем основную группу

                isSavingSettings = false;
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-saved"></span>&nbsp;Сохранить настройки');

                if ( response.success ) {
                    // Обновляем поля значениями из ответа сервера
                    if ( response.data.saved ) {
                        $( '#ptaicb-bot-id' ).val( response.data.saved.bot_id || '' );
                        $( '#ptaicb-bot-token' ).val( response.data.saved.bot_token || '' );
                        $( '#ptaicb-user-email' ).val( response.data.saved.user_email || '' );
                    }

                    // ── Диагностический блок в HTML ──────────────────────────
                    var diagHtml = '✓ ' + escapeHtml( response.data.message );
                    if ( response.data.diag ) {
                        var d = response.data.diag;
                        diagHtml += '<hr style="margin:10px 0;border-color:rgba(0,0,0,.1);">';
                        diagHtml += '<strong>🔍 Диагностика файловой записи:</strong><br>';
                        diagHtml += '<pre style="font-size:11px;line-height:1.7;margin:8px 0 0;white-space:pre-wrap;word-break:break-all;">';

                        diagHtml += '<b>Файл:</b> ' + escapeHtml( d.file_path ) + '\n';
                        diagHtml += '   Существует: ' + ( d.file_exists ? '✅' : '❌' ) + '\n';
                        diagHtml += '   Доступен для записи: ' + ( d.is_writable ? '✅' : '❌' ) + '\n';
                        diagHtml += '   Права файла: ' + escapeHtml( String( d.file_perms ) ) + '\n';
                        diagHtml += '   Владелец файла: ' + escapeHtml( String( d.file_owner ) ) + '\n\n';

                        diagHtml += '<b>Папка:</b> ' + escapeHtml( d.dir_path ) + '\n';
                        diagHtml += '   Доступна для записи: ' + ( d.dir_writable ? '✅' : '❌' ) + '\n';
                        diagHtml += '   Права папки: ' + escapeHtml( String( d.dir_perms ) ) + '\n';
                        diagHtml += '   Владелец папки: ' + escapeHtml( String( d.dir_owner ) ) + '\n';
                        diagHtml += '   PHP-пользователь: ' + escapeHtml( String( d.php_user ) ) + '\n\n';

                        diagHtml += '<b>Получено из формы:</b>\n';
                        diagHtml += '   bot_id     = "' + escapeHtml( d.bot_id_preview ) + '" (' + d.bot_id_len + ' символов)\n';
                        diagHtml += '   bot_token  = ' + escapeHtml( d.bot_token_preview ) + ' (' + d.bot_token_len + ' символов)\n';
                        diagHtml += '   user_email = "' + escapeHtml( d.user_email_val ) + '" (' + d.user_email_len + ' символов)\n\n';

                        diagHtml += '<b>JSON для записи (' + d.json_to_write_len + ' байт):</b>\n';
                        diagHtml += escapeHtml( d.json_to_write_preview || d.json_to_write || '' ) + '\n\n';

                        diagHtml += '<b>Результат file_put_contents:</b> ' + d.write_result + ' байт записано\n\n';

                        diagHtml += '<b>Прочитано обратно:</b>\n';
                        diagHtml += '   bot_id     = "' + escapeHtml( d.read_back_bot_id ) + '"\n';
                        diagHtml += '   bot_token  = ' + escapeHtml( d.read_back_bot_token ) + ' (' + d.read_back_token_len + ' символов)\n';
                        diagHtml += '   user_email = "' + escapeHtml( d.read_back_user_email ) + '"\n\n';

                        diagHtml += '<b>Размер файла:</b> ' + d.file_size_after + ' байт\n\n';

                        diagHtml += '<b>Сырое содержимое файла:</b>\n';
                        diagHtml += escapeHtml( d.raw_file_content ) + '\n';

                        diagHtml += '</pre>';
                    }
                    showResult( $res, 'success', diagHtml );
                } else {
                    // ═══════════════════════════════════════════════════════════
                    // ALERT при ошибке от сервера
                    // ═══════════════════════════════════════════════════════════
                    var errText = '❌ ОШИБКА СОХРАНЕНИЯ НАСТРОЕК\n';
                    errText += '═══════════════════════════════════════\n\n';
                    errText += 'Сообщение: ' + ( response.data ? response.data.message : '(нет response.data)' ) + '\n\n';
                    errText += 'Полный ответ сервера:\n';
                    errText += JSON.stringify( response, null, 2 );
                    alert( errText );

                    showResult( $res, 'error', '✗ ' + escapeHtml( response.data.message ) );
                }
            },
            error: function ( xhr, status, errorThrown ) {
                // ═══════════════════════════════════════════════════════════
                // КОНСОЛЬ: полный лог ошибки
                // ═══════════════════════════════════════════════════════════
                console.group( '%c[PTAICB] ❌ AJAX ОШИБКА', 'color:#d63638;font-weight:bold;font-size:14px' );
                console.error( 'status:', status );
                console.error( 'errorThrown:', errorThrown );
                console.error( 'xhr.status:', xhr.status );
                console.error( 'xhr.statusText:', xhr.statusText );
                console.error( 'xhr.responseText:', xhr.responseText );
                console.error( 'xhr.getAllResponseHeaders():', xhr.getAllResponseHeaders() );
                console.groupEnd();

                isSavingSettings = false;
                $btn.prop( 'disabled', false ).html('<span class="dashicons dashicons-saved"></span>&nbsp;Сохранить настройки');

                // ═══════════════════════════════════════════════════════════
                // ALERT при сетевой ошибке
                // ═══════════════════════════════════════════════════════════
                var errAlert = '❌ СЕТЕВАЯ ОШИБКА СОХРАНЕНИЯ НАСТРОЕК\n';
                errAlert += '═══════════════════════════════════════\n\n';
                errAlert += 'HTTP статус: ' + xhr.status + ' ' + xhr.statusText + '\n';
                errAlert += 'Ошибка: ' + ( errorThrown || status || 'Неизвестная' ) + '\n\n';
                errAlert += 'Ответ сервера (первые 1000 символов):\n';
                errAlert += ( xhr.responseText ? xhr.responseText.substring( 0, 1000 ) : '(пусто)' );
                alert( errAlert );

                var detail = errorThrown || status || 'Неизвестная ошибка';
                var rawText = xhr.responseText ? '\n\nОтвет сервера:\n' + xhr.responseText.substring( 0, 500 ) : '';
                showResult( $res, 'error', 'Ошибка соединения: ' + escapeHtml( detail ) + escapeHtml( rawText ) );
            }
        } );
    } );

    $( '#ptaicb-reset-tokens' ).on( 'click', function () {
        if ( ! confirm( 'Сбросить счётчик токенов до нуля?' ) ) return;

        $.ajax( {
            url: aipg_ajax.ajax_url, type: 'POST',
            data: { action: 'aipg_reset_tokens', security: aipg_ajax.settings_nonce },
            success: function ( response ) {
                if ( response.success ) {
                    serverTokens = 0;
                    renderTokens();
                }
            }
        } );
    } );

    /* ═══════════════════════════════════════════════════════════
       ОТЛАДКА — КНОПКИ ТЕСТИРОВАНИЯ
    ═══════════════════════════════════════════════════════════ */

    /**
     * Универсальная функция для запуска AJAX-теста отладки.
     * @param {string} action    — AJAX-экшен
     * @param {string} btnId     — ID кнопки
     * @param {string} resultId  — ID контейнера результата
     * @param {function} renderFn — функция(response.data) → HTML
     */
    function runDebugTest( action, btnId, resultId, renderFn ) {
        var $btn = $( '#' + btnId );
        var $res = $( '#' + resultId );

        if ( $btn.length === 0 ) return; // Не на странице отладки

        $btn.on( 'click', function () {
            $res.hide();
            $btn.prop( 'disabled', true ).find( '.dashicons' ).addClass( 'ptaicb-spin' );

            $.ajax( {
                url: aipg_ajax.ajax_url,
                type: 'POST',
                data: { action: action, security: aipg_ajax.settings_nonce },
                success: function ( response ) {
                    $btn.prop( 'disabled', false ).find( '.dashicons' ).removeClass( 'ptaicb-spin' );
                    if ( response.success ) {
                        $res.removeClass( 'is-error' ).addClass( 'is-success' ).html( renderFn( response.data ) ).slideDown();
                    } else {
                        $res.removeClass( 'is-success' ).addClass( 'is-error' ).html(
                            '<strong>Ошибка:</strong> ' + escapeHtml( response.data.message || 'Неизвестная ошибка' )
                        ).slideDown();
                    }
                },
                error: function ( xhr ) {
                    $btn.prop( 'disabled', false ).find( '.dashicons' ).removeClass( 'ptaicb-spin' );
                    $res.removeClass( 'is-success' ).addClass( 'is-error' ).html(
                        '<strong>Сетевая ошибка:</strong> ' + escapeHtml( xhr.statusText || 'Неизвестная' )
                    ).slideDown();
                }
            } );
        } );
    }

    // Тест 1: Подключение к БД
    runDebugTest( 'aipg_debug_db_status', 'ptaicb-test-db-connect', 'ptaicb-test-db-connect-result', function ( d ) {
        var html = '<strong>✅ ' + escapeHtml( d.message ) + '</strong>';
        html += '<table>';
        html += '<tr><th>Параметр</th><th>Значение</th></tr>';
        html += '<tr><td>Время запроса</td><td><code>' + escapeHtml( d.query_time ) + '</code></td></tr>';
        html += '<tr><td>Версия MySQL</td><td><code>' + escapeHtml( d.db_version ) + '</code></td></tr>';
        html += '<tr><td>Хост</td><td><code>' + escapeHtml( d.db_host ) + '</code></td></tr>';
        html += '<tr><td>База данных</td><td><code>' + escapeHtml( d.db_name ) + '</code></td></tr>';
        html += '<tr><td>Пользователь</td><td><code>' + escapeHtml( d.db_user ) + '</code></td></tr>';
        html += '<tr><td>Префикс</td><td><code>' + escapeHtml( d.db_prefix ) + '</code></td></tr>';
        html += '</table>';
        return html;
    } );

    // Тест 2: Чтение wp_options
    runDebugTest( 'aipg_debug_read_options', 'ptaicb-test-read-options', 'ptaicb-test-read-options-result', function ( d ) {
        var html = '<strong>✅ ' + escapeHtml( d.message ) + '</strong>';
        html += '<table>';
        html += '<tr><th>Ключ</th><th>Значение</th><th>Длина</th><th>Пусто?</th></tr>';
        $.each( d.options, function ( key, info ) {
            var emptyBadge = info.empty
                ? '<span style="color:#d63638;">⚠ Да</span>'
                : '<span style="color:#00a32a;">✓ Нет</span>';
            html += '<tr>';
            html += '<td><code>' + escapeHtml( key ) + '</code></td>';
            html += '<td><code>' + escapeHtml( info.value || '(пусто)' ) + '</code></td>';
            html += '<td>' + info.length + '</td>';
            html += '<td>' + emptyBadge + '</td>';
            html += '</tr>';
        } );
        html += '</table>';
        return html;
    } );

    // Тест 3: Запись/чтение wp_options
    runDebugTest( 'aipg_debug_write_options', 'ptaicb-test-write-options', 'ptaicb-test-write-options-result', function ( d ) {
        var matchIcon = d.match ? '✅' : '❌';
        var html = '<strong>' + matchIcon + ' ' + escapeHtml( d.message ) + '</strong>';
        html += '<table>';
        html += '<tr><th>Параметр</th><th>Значение</th></tr>';
        html += '<tr><td>Записано</td><td><code>' + escapeHtml( d.written ) + '</code></td></tr>';
        html += '<tr><td>Прочитано</td><td><code>' + escapeHtml( d.read_back ) + '</code></td></tr>';
        html += '<tr><td>Совпадает</td><td>' + ( d.match ? '<span style="color:#00a32a;">✓ Да</span>' : '<span style="color:#d63638;">✗ Нет</span>' ) + '</td></tr>';
        html += '<tr><td>Время записи</td><td><code>' + escapeHtml( d.write_time ) + '</code></td></tr>';
        html += '<tr><td>Время чтения</td><td><code>' + escapeHtml( d.read_time ) + '</code></td></tr>';
        html += '</table>';
        return html;
    } );

    // Тест 4: Прямой SQL-запрос
    runDebugTest( 'aipg_debug_raw_sql', 'ptaicb-test-raw-sql', 'ptaicb-test-raw-sql-result', function ( d ) {
        var html = '<strong>✅ ' + escapeHtml( d.message ) + '</strong>';
        html += '<p>Время запроса: <code>' + escapeHtml( d.query_time ) + '</code> | Таблица: <code>' + escapeHtml( d.table ) + '</code></p>';
        if ( d.rows && d.rows.length > 0 ) {
            html += '<table>';
            html += '<tr><th>Ключ</th><th>Значение</th><th>Длина</th><th>Autoload</th></tr>';
            $.each( d.rows, function ( i, row ) {
                html += '<tr>';
                html += '<td><code>' + escapeHtml( row.option_name ) + '</code></td>';
                html += '<td><code>' + escapeHtml( row.option_value || '(пусто)' ) + '</code></td>';
                html += '<td>' + row.length + '</td>';
                html += '<td><code>' + escapeHtml( row.autoload ) + '</code></td>';
                html += '</tr>';
            } );
            html += '</table>';
        } else {
            html += '<p><em>Записи не найдены (опции ещё не сохранялись).</em></p>';
        }
        return html;
    } );

    // Тест 5: AJAX-маршрут
    runDebugTest( 'aipg_debug_ajax_route', 'ptaicb-test-ajax-route', 'ptaicb-test-ajax-route-result', function ( d ) {
        var html = '<strong>✅ ' + escapeHtml( d.message ) + '</strong>';
        html += '<table>';
        html += '<tr><th>Параметр</th><th>Значение</th></tr>';
        html += '<tr><td>Время</td><td><code>' + escapeHtml( d.timestamp ) + '</code></td></tr>';
        html += '<tr><td>PHP</td><td><code>' + escapeHtml( d.php_version ) + '</code></td></tr>';
        html += '<tr><td>WordPress</td><td><code>' + escapeHtml( d.wp_version ) + '</code></td></tr>';
        html += '<tr><td>Текущий пользователь</td><td><code>' + escapeHtml( d.current_user ) + '</code></td></tr>';
        html += '<tr><td>ptaicb_manage_ai</td><td>' + ( d.can_manage ? '<span style="color:#00a32a;">✓ Да</span>' : '<span style="color:#d63638;">✗ Нет</span>' ) + '</td></tr>';
        html += '<tr><td>Memory usage</td><td><code>' + escapeHtml( d.memory_usage ) + '</code></td></tr>';
        html += '<tr><td>Plugin path</td><td><code style="font-size:11px;">' + escapeHtml( d.plugin_path ) + '</code></td></tr>';
        html += '</table>';
        return html;
    } );

    /* ═══════════════════════════════════════════════════════════
       ВСПОМОГАТЕЛЬНЫЕ
    ═══════════════════════════════════════════════════════════ */
    function showResult( $el, type, html ) {
        $el.removeClass( 'is-success is-error' ).addClass( type === 'success' ? 'is-success' : 'is-error' ).html( html ).show();
    }

    /** XSS-безопасная замена спецсимволов в тексте */
    function escapeHtml( str ) {
        if ( ! str ) return '';
        var div = document.createElement( 'div' );
        div.appendChild( document.createTextNode( str ) );
        return div.innerHTML;
    }

    /** XSS-безопасная замена спецсимволов для атрибутов */
    function escapeAttr( str ) {
        if ( ! str ) return '';
        return str.replace( /&/g, '&amp;' ).replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
    }
} );
