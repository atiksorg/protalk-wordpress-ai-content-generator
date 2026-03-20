<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * AIPG_FileTextExtractor
 *
 * Извлечение текстового содержимого из загруженных файлов на стороне PHP.
 * Решает проблему: ИИ-модели не умеют скачивать файлы по URL.
 * Вместо передачи URL файла в промпт, передаётся извлечённый текст.
 *
 * Поддерживаемые форматы:
 *   - TXT, CSV, RTF — чтение напрямую
 *   - PDF — встроенный парсер (без внешних библиотек)
 *   - DOCX — через ZipArchive (встроен в PHP)
 *
 * Изображения (JPG, PNG, GIF, WebP, SVG) — передаются как URL
 * (модели с Vision могут их обрабатывать).
 */
class AIPG_FileTextExtractor {

    /**
     * Максимальное количество символов текста на один файл (защита от переполнения контекста).
     */
    const MAX_CHARS_PER_FILE = 15000;

    /**
     * Извлечь текст из файла по пути.
     *
     * @param string $file_path  Абсолютный путь к файлу на сервере.
     * @param string $file_name  Оригинальное имя файла (для определения типа).
     * @return string|WP_Error   Извлечённый текст или WP_Error при ошибке.
     */
    public static function extract( $file_path, $file_name ) {
        if ( ! file_exists( $file_path ) ) {
            return new WP_Error( 'ptaicb_file_not_found', "Файл не найден: {$file_name}" );
        }

        $extension = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );

        switch ( $extension ) {
            case 'txt':
            case 'csv':
                return self::extract_text( $file_path );

            case 'rtf':
                return self::extract_rtf( $file_path );

            case 'pdf':
                return self::extract_pdf( $file_path );

            case 'docx':
                return self::extract_docx( $file_path );

            // Изображения — возвращаем URL, а не текст
            case 'jpg':
            case 'jpeg':
            case 'png':
            case 'gif':
            case 'webp':
            case 'svg':
            case 'bmp':
            case 'ico':
                return ''; // Изображения обрабатываются отдельно через URL

            default:
                return new WP_Error( 'ptaicb_unsupported_format', "Формат .{$extension} не поддерживается для извлечения текста." );
        }
    }

    /**
     * Извлечь текст из простого текстового файла (TXT, CSV).
     *
     * @param string $file_path
     * @return string
     */
    private static function extract_text( $file_path ) {
        $content = file_get_contents( $file_path );
        if ( $content === false ) {
            return new WP_Error( 'ptaicb_read_error', 'Не удалось прочитать текстовый файл.' );
        }

        // Определяем кодировку и конвертируем в UTF-8
        $encoding = mb_detect_encoding( $content, 'UTF-8, Windows-1251, KOI8-R, ISO-8859-1', true );
        if ( $encoding && $encoding !== 'UTF-8' ) {
            $content = mb_convert_encoding( $content, 'UTF-8', $encoding );
        }

        return self::truncate( $content );
    }

    /**
     * Извлечь текст из RTF-файла (базовый парсер).
     * Убирает RTF-теги и оставляет только текст.
     *
     * @param string $file_path
     * @return string
     */
    private static function extract_rtf( $file_path ) {
        $content = file_get_contents( $file_path );
        if ( $content === false ) {
            return new WP_Error( 'ptaicb_read_error', 'Не удалось прочитать RTF-файл.' );
        }

        // Базовое извлечение текста из RTF: убираем управляющие последовательности
        // Сохраняем текст между тегами, декодируем escape-последовательности
        $text = preg_replace( '/\\\\[a-z]+\d* ?/i', '', $content ); // \par, \b, \fs24 и т.д.
        $text = preg_replace( '/\\\\[\'\"][0-9a-fA-F]{2}/', '', $text ); // \'c0
        $text = preg_replace( '/\{[^{}]*\}/', '', $text ); // группы {...}
        $text = preg_replace( '/[{}]/', '', $text ); // оставшиеся скобки
        $text = preg_replace( '/\s+/', ' ', $text ); // нормализация пробелов
        $text = trim( $text );

        // Декодируем escape-последовательности символов (\'XX)
        $text = preg_replace_callback( "/\\\\'([0-9a-fA-F]{2})/", function( $m ) {
            return chr( hexdec( $m[1] ) );
        }, $text );

        return self::truncate( $text );
    }

    /**
     * Извлечь текст из PDF-файла (встроенный парсер без внешних библиотек).
     * Парсит потоковые объекты PDF и извлекает текст между BT...ET.
     *
     * @param string $file_path
     * @return string|WP_Error
     */
    private static function extract_pdf( $file_path ) {
        $content = file_get_contents( $file_path );
        if ( $content === false ) {
            return new WP_Error( 'ptaicb_read_error', 'Не удалось прочитать PDF-файл.' );
        }

        // Проверяем что это действительно PDF
        if ( strpos( $content, '%PDF' ) !== 0 ) {
            return new WP_Error( 'ptaicb_invalid_pdf', 'Файл не является корректным PDF.' );
        }

        $text = '';

        // Извлекаем текстовые потоки (между stream и endstream)
        if ( preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $content, $matches ) ) {
            foreach ( $matches[1] as $stream_data ) {
                // Декодируем поток (FlateDecode или сырой)
                $decoded = self::decode_pdf_stream( $stream_data );
                if ( $decoded === false ) {
                    continue;
                }

                // Извлекаем текстовые операции: Tj, TJ, ', "
                // Tj — одна строка: (текст) Tj
                if ( preg_match_all( '/\(([^)]*)\)\s*Tj/', $decoded, $tj_matches ) ) {
                    foreach ( $tj_matches[1] as $tj_text ) {
                        $text .= self::decode_pdf_string( $tj_text ) . ' ';
                    }
                }

                // TJ — массив строк: [(текст1) -10 (текст2)] TJ
                if ( preg_match_all( '/\[((?:\([^)]*\)|[^\]])*)\]\s*TJ/', $decoded, $tj_array_matches ) ) {
                    foreach ( $tj_array_matches[1] as $tj_array ) {
                        // Извлекаем строки из массива
                        if ( preg_match_all( '/\(([^)]*)\)/', $tj_array, $arr_str_matches ) ) {
                            foreach ( $arr_str_matches[1] as $arr_str ) {
                                $decoded_str = self::decode_pdf_string( $arr_str );
                                // Если предыдущий элемент был отрицательным числом — это пробел
                                $text .= $decoded_str;
                            }
                        }
                        $text .= ' ';
                    }
                }
            }
        }

        $text = trim( preg_replace( '/\s+/', ' ', $text ) );

        if ( empty( $text ) ) {
            return new WP_Error( 'ptaicb_pdf_no_text', 'Не удалось извлечь текст из PDF. Возможно, файл содержит сканированные изображения (OCR не поддерживается).' );
        }

        return self::truncate( $text );
    }

    /**
     * Декодировать PDF-поток (поддержка FlateDecode).
     *
     * @param string $stream_data
     * @return string|false
     */
    private static function decode_pdf_stream( $stream_data ) {
        // Пробуем FlateDecode (zlib)
        if ( function_exists( 'gzinflate' ) ) {
            $decoded = @gzinflate( $stream_data );
            if ( $decoded !== false ) {
                return $decoded;
            }
        }

        // Пробуем с удалением первых 2 байт (zlib header)
        if ( function_exists( 'gzinflate' ) && strlen( $stream_data ) > 2 ) {
            $decoded = @gzinflate( substr( $stream_data, 2 ) );
            if ( $decoded !== false ) {
                return $decoded;
            }
        }

        // Возвращаем сырые данные (может быть не сжатый поток)
        return $stream_data;
    }

    /**
     * Декодировать PDF-строку (escape-последовательности).
     *
     * @param string $str
     * @return string
     */
    private static function decode_pdf_string( $str ) {
        // Обработка escape-последовательностей: \n, \r, \t, \(, \), \\, \NNN (octal)
        $result = '';
        $len = strlen( $str );
        for ( $i = 0; $i < $len; $i++ ) {
            if ( $str[$i] === '\\' && $i + 1 < $len ) {
                $next = $str[$i + 1];
                switch ( $next ) {
                    case 'n':  $result .= "\n"; $i++; break;
                    case 'r':  $result .= "\r"; $i++; break;
                    case 't':  $result .= "\t"; $i++; break;
                    case 'b':  $result .= "\x08"; $i++; break;
                    case 'f':  $result .= "\x0c"; $i++; break;
                    case '(':  $result .= '(';  $i++; break;
                    case ')':  $result .= ')';  $i++; break;
                    case '\\': $result .= '\\'; $i++; break;
                    default:
                        // Восьмеричная последовательность (до 3 цифр)
                        if ( preg_match( '/^[0-7]{1,3}/', substr( $str, $i + 1 ), $oct_matches ) ) {
                            $result .= chr( octdec( $oct_matches[0] ) );
                            $i += strlen( $oct_matches[0] );
                        } else {
                            $result .= $next;
                            $i++;
                        }
                        break;
                }
            } else {
                // Заменяем специальные символы на пробелы (типично для PDF)
                if ( ord( $str[$i] ) < 32 && $str[$i] !== "\n" && $str[$i] !== "\r" && $str[$i] !== "\t" ) {
                    $result .= ' ';
                } else {
                    $result .= $str[$i];
                }
            }
        }
        return $result;
    }

    /**
     * Извлечь текст из DOCX-файла через ZipArchive.
     * DOCX — это ZIP-архив, текст хранится в word/document.xml.
     *
     * @param string $file_path
     * @return string|WP_Error
     */
    private static function extract_docx( $file_path ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'ptaicb_no_zip', 'Расширение ZipArchive не доступно на сервере. Невозможно извлечь текст из DOCX.' );
        }

        $zip = new ZipArchive();
        if ( $zip->open( $file_path ) !== true ) {
            return new WP_Error( 'ptaicb_docx_open', 'Не удалось открыть DOCX-файл (повреждённый архив).' );
        }

        // Читаем основной документ
        $document_xml = $zip->getFromName( 'word/document.xml' );
        if ( $document_xml === false ) {
            $zip->close();
            return new WP_Error( 'ptaicb_docx_structure', 'DOCX-файл не содержит word/document.xml. Повреждённый файл.' );
        }

        $zip->close();

        // Парсим XML и извлекаем текст из тегов <w:t>
        $text = '';
        $xml = @simplexml_load_string( $document_xml );

        if ( $xml === false ) {
            // Fallback: regex-парсинг если simplexml не справился
            if ( preg_match_all( '/<w:t[^>]*>(.*?)<\/w:t>/s', $document_xml, $matches ) ) {
                $text = implode( ' ', $matches[1] );
            }
        } else {
            // Регистрируем namespace Word
            $xml->registerXPathNamespace( 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );
            $nodes = $xml->xpath( '//w:t' );
            if ( $nodes ) {
                foreach ( $nodes as $node ) {
                    $text .= (string) $node . ' ';
                }
            }
        }

        // Декодируем HTML-сущности если есть
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML401, 'UTF-8' );
        $text = trim( preg_replace( '/\s+/', ' ', $text ) );

        if ( empty( $text ) ) {
            return new WP_Error( 'ptaicb_docx_empty', 'DOCX-файл не содержит извлекаемого текста.' );
        }

        return self::truncate( $text );
    }

    /**
     * Обрезать текст до лимита символов с сохранением целых слов.
     *
     * @param string $text
     * @return string
     */
    private static function truncate( $text ) {
        if ( mb_strlen( $text ) <= self::MAX_CHARS_PER_FILE ) {
            return $text;
        }

        $truncated = mb_substr( $text, 0, self::MAX_CHARS_PER_FILE );
        // Обрезаем до последнего пробела, чтобы не разрывать слова
        $last_space = mb_strrpos( $truncated, ' ' );
        if ( $last_space !== false ) {
            $truncated = mb_substr( $truncated, 0, $last_space );
        }

        return $truncated . "\n\n[... текст обрезан, всего " . mb_strlen( $text ) . " символов, показано " . mb_strlen( $truncated ) . " ...]";
    }
}
