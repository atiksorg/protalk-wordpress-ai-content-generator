<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ProTalkRouterService
 *
 * Единственный сервис для всех запросов к ИИ через роутер ProTalk.
 * Все вызовы ИИ в плагине должны идти ТОЛЬКО через этот класс.
 *
 * Роутер: https://ai.pro-talk.ru/api/router
 */
class ProTalkRouterService {

    const ROUTER_URL  = 'https://ai.pro-talk.ru/api/router';
    const PLATFORM    = 'ProTalk';
    const DEFAULT_MODEL = 'openai/gpt-5.4-mini';

    const AVAILABLE_MODELS = [
        'openai/gpt-5.4-mini'              => 'GPT-5.4 Mini (по умолчанию)',
        'openai/gpt-5.4-nano'              => 'GPT-5.4 Nano',
        'z-ai/glm-5-turbo'                 => 'GLM-5 Turbo',
        'openai/gpt-5-mini'                => 'GPT-5 Mini',
        'x-ai/grok-4.1-fast'               => 'Grok 4.1 Fast',
        'anthropic/claude-haiku-4.5'       => 'Claude Haiku 4.5',
        'google/gemini-3-pro-preview'      => 'Gemini 3 Pro Preview',
        'google/gemini-3-flash-preview'    => 'Gemini 3 Flash Preview',
    ];

    /**
     * Основной метод отправки запроса к ИИ.
     *
     * @param array  $messages     Массив сообщений в формате [['role' => 'user', 'content' => '...']]
     * @param string $model        Идентификатор модели (если null — берётся из настроек или DEFAULT_MODEL)
     * @param float  $temperature  Температура генерации
     * @param int    $max_tokens   Максимум токенов в ответе
     * @param array  $tools        Инструменты (functions) для tool-calling, если нужны
     * @param string $tool_choice  Режим выбора инструмента: 'auto', 'required' и т.д.
     *
     * @return array|WP_Error  Массив ['content' => string, 'usage' => array] или WP_Error
     */
    public static function chat(
        array $messages,
        $model       = null,
        $temperature = 0.7,
        $max_tokens  = 2048,
        $tools       = [],
        $tool_choice = 'auto'
    ) {
        // --- Получаем учётные данные из wp_options ---
        $bot_id     = get_option( 'ptaicb_bot_id', '' );
        $bot_token  = get_option( 'ptaicb_bot_token', '' );
        $user_email = get_option( 'ptaicb_user_email', '' );

        if ( empty( $bot_id ) || empty( $bot_token ) ) {
            return new WP_Error(
                'ptaicb_no_credentials',
                'Не заданы Bot ID или Bot Token. Перейдите в раздел «Настройки» плагина.'
            );
        }

        // --- Формируем AUTH_TOKEN по схеме: {bot_id}_{bot_token} ---
        $auth_token = $bot_id . '_' . $bot_token;

        // --- Определяем модель ---
        if ( empty( $model ) ) {
            $model = get_option( 'ptaicb_ai_model', self::DEFAULT_MODEL );
        }
        if ( ! array_key_exists( $model, self::AVAILABLE_MODELS ) ) {
            $model = self::DEFAULT_MODEL;
        }

        // --- Собираем payload ---
        $payload = [
            'base_url'    => 'https://openrouter.ai/api/v1/chat/completions',
            'platform'    => self::PLATFORM,
            'user_email'  => $user_email,
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => (float) $temperature,
            'max_tokens'  => (int) $max_tokens,
            'stream'      => false,
        ];

        if ( ! empty( $tools ) ) {
            $payload['tools']       = $tools;
            $payload['tool_choice'] = $tool_choice;
        }

        // --- HTTP-запрос через WordPress HTTP API ---
        $response = wp_remote_post( self::ROUTER_URL, [
            'headers' => [
                'Authorization' => 'Bearer ' . $auth_token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( $payload ),
            'timeout' => 60,
        ] );

        // --- Обработка сетевых ошибок ---
        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'ptaicb_request_failed',
                'Ошибка соединения с роутером ProTalk: ' . $response->get_error_message()
            );
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        $body_raw  = wp_remote_retrieve_body( $response );
        $data      = json_decode( $body_raw, true );

        if ( $http_code !== 200 ) {
            $err_msg = isset( $data['error']['message'] ) ? $data['error']['message'] : "HTTP {$http_code}";
            return new WP_Error( 'ptaicb_api_error', 'Ошибка API ProTalk: ' . $err_msg );
        }

        if ( empty( $data['choices'][0]['message'] ) ) {
            return new WP_Error( 'ptaicb_empty_response', 'Роутер вернул пустой ответ.' );
        }

        $message = $data['choices'][0]['message'];
        $usage   = isset( $data['usage'] ) ? $data['usage'] : [
            'prompt_tokens'     => 0,
            'completion_tokens' => 0,
            'total_tokens'      => 0,
        ];

        return [
            'content'    => isset( $message['content'] ) ? trim( $message['content'] ) : '',
            'tool_calls' => isset( $message['tool_calls'] ) ? $message['tool_calls'] : [],
            'model'      => $model,
            'usage'      => $usage,
        ];
    }

    /**
     * Вспомогательный метод: простой вопрос → строка-ответ.
     * Удобен для быстрых вызовов без tool-calling.
     *
     * @param string $prompt
     * @param string|null $model
     * @return string|WP_Error
     */
    public static function ask( $prompt, $model = null ) {
        $result = self::chat(
            [ [ 'role' => 'user', 'content' => $prompt ] ],
            $model
        );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return $result;
    }

    /**
     * Возвращает список доступных моделей.
     *
     * @return array  [ 'model_id' => 'Название модели' ]
     */
    public static function get_available_models() {
        return self::AVAILABLE_MODELS;
    }

    /**
     * Возвращает текущую выбранную модель (из настроек или дефолтную).
     *
     * @return string
     */
    public static function get_current_model() {
        $model = get_option( 'ptaicb_ai_model', self::DEFAULT_MODEL );
        if ( ! array_key_exists( $model, self::AVAILABLE_MODELS ) ) {
            return self::DEFAULT_MODEL;
        }
        return $model;
    }

    /**
     * Возвращает человекочитаемое название текущей модели.
     *
     * @return string
     */
    public static function get_current_model_label() {
        $model  = self::get_current_model();
        $models = self::AVAILABLE_MODELS;
        return isset( $models[ $model ] ) ? $models[ $model ] : $model;
    }
}
