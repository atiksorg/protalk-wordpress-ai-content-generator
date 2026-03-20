<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_FileValidator
 *
 * Строгая серверная валидация загружаемых файлов.
 * Защищает от обхода JS-проверок и загрузки вредоносных файлов.
 *
 * Безопасность:
 *   - Белый список расширений
 *   - Проверка реального MIME-типа через finfo (не доверяем клиенту)
 *   - Проверка magic bytes
 *   - Лимит размера файла
 */
class AIPG_FileValidator {

    /**
     * Максимальный размер файла в байтах (по умолчанию 10 МБ).
     */
    const MAX_FILE_SIZE = 10485760; // 10 MB

    /**
     * Белый список разрешённых расширений.
     * @var array
     */
    const ALLOWED_EXTENSIONS = [
        // Изображения
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico',
        // Документы
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        // Текст
        'txt', 'csv', 'rtf',
    ];

    /**
     * Маппинг расширений → допустимые MIME-типы.
     * Используется для двойной проверки: расширение + реальный MIME.
     * @var array
     */
    const MIME_MAP = [
        'jpg'  => [ 'image/jpeg' ],
        'jpeg' => [ 'image/jpeg' ],
        'png'  => [ 'image/png' ],
        'gif'  => [ 'image/gif' ],
        'webp' => [ 'image/webp' ],
        'svg'  => [ 'image/svg+xml' ],
        'bmp'  => [ 'image/bmp', 'image/x-ms-bmp' ],
        'ico'  => [ 'image/x-icon', 'image/vnd.microsoft.icon' ],
        'pdf'  => [ 'application/pdf' ],
        'doc'  => [ 'application/msword' ],
        'docx' => [ 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ],
        'xls'  => [ 'application/vnd.ms-excel' ],
        'xlsx' => [ 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' ],
        'ppt'  => [ 'application/vnd.ms-powerpoint' ],
        'pptx' => [ 'application/vnd.openxmlformats-officedocument.presentationml.presentation' ],
        'txt'  => [ 'text/plain', 'application/plain' ],
        'csv'  => [ 'text/csv', 'text/plain', 'application/csv' ],
        'rtf'  => [ 'application/rtf', 'text/rtf' ],
    ];

    /**
     * Валидация загруженного файла.
     *
     * @param array $file  Элемент из массива $_FILES (name, type, tmp_name, error, size)
     * @return true|WP_Error  true при успехе, WP_Error при ошибке
     */
    public static function validate( array $file ) {
        // Проверка на ошибки загрузки PHP
        if ( isset( $file['error'] ) && $file['error'] !== UPLOAD_ERR_OK ) {
            return new WP_Error(
                'ptaicb_upload_error',
                self::get_upload_error_message( $file['error'] )
            );
        }

        // Проверка наличия временного файла
        if ( empty( $file['tmp_name'] ) || ! file_exists( $file['tmp_name'] ) ) {
            return new WP_Error( 'ptaicb_no_file', 'Файл не был загружен на сервер.' );
        }

        // Проверка размера
        $file_size = filesize( $file['tmp_name'] );
        if ( $file_size > self::MAX_FILE_SIZE ) {
            $max_mb = round( self::MAX_FILE_SIZE / 1048576, 1 );
            return new WP_Error(
                'ptaicb_file_too_large',
                sprintf( 'Файл "%s" превышает лимит %s МБ.', esc_html( $file['name'] ), $max_mb )
            );
        }

        // Проверка расширения
        $extension = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        if ( ! in_array( $extension, self::ALLOWED_EXTENSIONS, true ) ) {
            return new WP_Error(
                'ptaicb_bad_extension',
                sprintf( 'Расширение ".%s" не разрешено. Разрешены: %s',
                    esc_html( $extension ),
                    implode( ', ', array_map( function( $ext ) { return '.' . $ext; }, self::ALLOWED_EXTENSIONS ) )
                )
            );
        }

        // Проверка реального MIME-типа через finfo
        $real_mime = self::detect_mime_type( $file['tmp_name'] );
        $allowed_mimes = self::MIME_MAP[ $extension ] ?? [];

        if ( ! empty( $allowed_mimes ) && ! in_array( $real_mime, $allowed_mimes, true ) ) {
            return new WP_Error(
                'ptaicb_mime_mismatch',
                sprintf( 'Файл "%s" имеет тип "%s", но ожидается "%s". Файл может быть подменён.',
                    esc_html( $file['name'] ),
                    esc_html( $real_mime ),
                    implode( ' или ', $allowed_mimes )
                )
            );
        }

        // Дополнительная проверка: SVG — это XML, проверяем на наличие скриптов
        if ( $extension === 'svg' ) {
            $svg_content = file_get_contents( $file['tmp_name'] );
            if ( preg_match( '/<script[\s>]/i', $svg_content ) ) {
                return new WP_Error(
                    'ptaicb_svg_script',
                    'SVG-файл содержит тег <script>. Загрузка заблокирована в целях безопасности.'
                );
            }
        }

        return true;
    }

    /**
     * Определяет реальный MIME-тип файла через finfo.
     *
     * @param string $file_path  Путь к файлу
     * @return string  MIME-тип или 'application/octet-stream'
     */
    private static function detect_mime_type( $file_path ) {
        if ( function_exists( 'finfo_open' ) ) {
            $finfo = finfo_open( FILEINFO_MIME_TYPE );
            if ( $finfo ) {
                $mime = finfo_file( $finfo, $file_path );
                finfo_close( $finfo );
                return $mime ?: 'application/octet-stream';
            }
        }

        // Fallback: mime_content_type (устаревший, но надёжный)
        if ( function_exists( 'mime_content_type' ) ) {
            return mime_content_type( $file_path ) ?: 'application/octet-stream';
        }

        return 'application/octet-stream';
    }

    /**
     * Получить человекочитаемое описание ошибки загрузки PHP.
     *
     * @param int $code  Код ошибки из $_FILES['error']
     * @return string
     */
    private static function get_upload_error_message( $code ) {
        $messages = [
            UPLOAD_ERR_INI_SIZE   => 'Файл превышает директиву upload_max_filesize в php.ini.',
            UPLOAD_ERR_FORM_SIZE  => 'Файл превышает директиву MAX_FILE_SIZE в HTML-форме.',
            UPLOAD_ERR_PARTIAL    => 'Файл был загружен только частично.',
            UPLOAD_ERR_NO_FILE    => 'Файл не был загружен.',
            UPLOAD_ERR_NO_TMP_DIR => 'Отсутствует временная папка на сервере.',
            UPLOAD_ERR_CANT_WRITE => 'Не удалось записать файл на диск.',
            UPLOAD_ERR_EXTENSION  => 'Загрузка файла остановлена расширением PHP.',
        ];

        return $messages[ $code ] ?? "Неизвестная ошибка загрузки (код: {$code}).";
    }
}
