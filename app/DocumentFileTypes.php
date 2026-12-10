<?php

declare(strict_types=1);

namespace NewDoc;

/**
 * Lista fechada de formatos aceitos no repositório de documentos.
 * O tipo de conteúdo servido sai desta tabela (nunca do cliente) e só formatos seguros abrem no navegador.
 */
final class DocumentFileTypes
{
    /** Categorias que não exigem a permissão de revelar credenciais para abrir ou baixar. */
    private const MEDIA_CATEGORIES = ['pdf', 'imagem', 'audio'];

    private const CATEGORY_LABELS = [
        'pdf' => 'PDF',
        'imagem' => 'Imagem',
        'audio' => 'Áudio',
        'planilha' => 'Planilha',
        'documento' => 'Documento de texto',
        'apresentacao' => 'Apresentação',
        'texto' => 'Texto',
        'arquivo' => 'Arquivo compactado',
    ];

    private const OPEN_HINTS = [
        'planilha' => 'O navegador não abre planilhas. Baixe o arquivo e abra com o Excel instalado.',
        'documento' => 'O navegador não abre este documento. Baixe o arquivo e abra com o Word instalado.',
        'apresentacao' => 'O navegador não abre apresentações. Baixe o arquivo e abra com o PowerPoint instalado.',
        'texto' => 'Baixe o arquivo para abrir no aplicativo instalado.',
        'arquivo' => 'Baixe o arquivo para abrir no aplicativo instalado.',
    ];

    /** extensão => [categoria, tipo de conteúdo servido, abre no navegador, tipos detectados pelo finfo] */
    private const TYPES = [
        'pdf' => ['pdf', 'application/pdf', true, ['application/pdf']],
        'png' => ['imagem', 'image/png', true, ['image/png']],
        'jpg' => ['imagem', 'image/jpeg', true, ['image/jpeg']],
        'jpeg' => ['imagem', 'image/jpeg', true, ['image/jpeg']],
        'gif' => ['imagem', 'image/gif', true, ['image/gif']],
        'webp' => ['imagem', 'image/webp', true, ['image/webp']],
        'bmp' => ['imagem', 'image/bmp', true, ['image/bmp', 'image/x-ms-bmp']],
        'mp3' => ['audio', 'audio/mpeg', true, ['audio/mpeg']],
        'wav' => ['audio', 'audio/wav', true, ['audio/x-wav', 'audio/wav', 'audio/vnd.wave']],
        'ogg' => ['audio', 'audio/ogg', true, ['audio/ogg', 'application/ogg']],
        'm4a' => ['audio', 'audio/mp4', true, ['audio/mp4', 'audio/x-m4a', 'video/mp4']],
        'aac' => ['audio', 'audio/aac', true, ['audio/aac', 'audio/x-hx-aac-adts']],
        'flac' => ['audio', 'audio/flac', true, ['audio/flac', 'audio/x-flac']],
        'xlsx' => ['planilha', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', false,
            ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip']],
        'xls' => ['planilha', 'application/vnd.ms-excel', false,
            ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage']],
        'ods' => ['planilha', 'application/vnd.oasis.opendocument.spreadsheet', false,
            ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip']],
        'csv' => ['planilha', 'text/csv; charset=UTF-8', false,
            ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel']],
        'docx' => ['documento', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', false,
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip']],
        'doc' => ['documento', 'application/msword', false,
            ['application/msword', 'application/CDFV2', 'application/x-ole-storage']],
        'odt' => ['documento', 'application/vnd.oasis.opendocument.text', false,
            ['application/vnd.oasis.opendocument.text', 'application/zip']],
        'pptx' => ['apresentacao', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', false,
            ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip']],
        'txt' => ['texto', 'text/plain; charset=UTF-8', true, ['text/plain']],
        'log' => ['texto', 'text/plain; charset=UTF-8', true, ['text/plain']],
        'json' => ['texto', 'application/json', false, ['application/json', 'text/plain']],
        'xml' => ['texto', 'application/xml', false, ['text/xml', 'application/xml', 'text/plain']],
        'zip' => ['arquivo', 'application/zip', false, ['application/zip']],
    ];

    public static function extensionOf(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));

        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    public static function isAllowed(string $extension): bool
    {
        return isset(self::TYPES[$extension]);
    }

    public static function category(string $extension): string
    {
        return self::TYPES[$extension][0] ?? 'arquivo';
    }

    public static function categoryLabel(string $extension): string
    {
        return self::CATEGORY_LABELS[self::category($extension)] ?? 'Arquivo';
    }

    public static function contentType(string $extension): string
    {
        return self::TYPES[$extension][1] ?? 'application/octet-stream';
    }

    public static function opensInBrowser(string $extension): bool
    {
        return (self::TYPES[$extension][2] ?? false) === true;
    }

    public static function requiresSecretsPermission(string $extension): bool
    {
        return !in_array(self::category($extension), self::MEDIA_CATEGORIES, true);
    }

    public static function openHint(string $extension): string
    {
        return self::OPEN_HINTS[self::category($extension)] ?? 'Baixe o arquivo para abrir no aplicativo instalado.';
    }

    public static function matchesMime(string $extension, string|false $detected): bool
    {
        return $detected !== false && in_array($detected, self::TYPES[$extension][3] ?? [], true);
    }

    public static function acceptAttribute(): string
    {
        return implode(',', array_map(static fn (string $extension): string => '.' . $extension, array_keys(self::TYPES)));
    }

    public static function allowedLabel(): string
    {
        return 'PDF; imagens (PNG, JPG, GIF, WEBP, BMP); áudio (MP3, WAV, OGG, M4A, AAC, FLAC); '
            . 'Excel (XLSX, XLS, ODS, CSV); Word (DOCX, DOC, ODT); PPTX; TXT, LOG, JSON, XML e ZIP';
    }

    /** Cabeçalho Content-Disposition sem aspas, barras ou quebras de linha vindas do nome original. */
    public static function disposition(string $mode, string $originalName): string
    {
        $mode = $mode === 'inline' ? 'inline' : 'attachment';
        $name = basename(str_replace('\\', '/', $originalName));
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/', '', $name);
        $name = trim($name);
        if ($name === '' || $name === '.') {
            $name = 'documento';
        }
        if (strlen($name) > 180) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $name = substr($name, 0, 150) . ($extension === '' ? '' : '.' . $extension);
        }
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', $name);

        return $mode . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }
}
