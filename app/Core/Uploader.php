<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\FileEntry;
use RuntimeException;

/**
 * Общая точка загрузки файлов для файлового менеджера и полей изображений
 * (обложка проекта, фото сотрудника, логотип и т.п.). Работает только с
 * $_FILES-подобным массивом, генерирует случайное имя на диске и проверяет
 * реальный MIME-тип содержимого (а не расширение из имени файла).
 */
final class Uploader
{
    private const MAX_SIZE_BYTES = 20 * 1024 * 1024; // 20 МБ

    // Disk Space Guard: минимум свободного места, ниже которого загрузки
    // блокируются (максимум из 500 МБ и 5% от общего объёма диска).
    private const MIN_FREE_BYTES = 500 * 1024 * 1024;
    private const MIN_FREE_RATIO = 0.05;

    private const ALLOWED = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'zip' => 'application/zip',
        'txt' => 'text/plain',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'mp4' => 'video/mp4',
        'mp3' => 'audio/mpeg',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'aac' => 'audio/aac',
        'm4a' => 'audio/mp4',
    ];

    /**
     * Код страницы (стили и скрипты) загружается отдельным разрешением: это
     * та же поверхность доверия, что и поля «произвольный CSS/JS» — только
     * супер-администратор. В общий ALLOWED эти расширения класть нельзя:
     * через Uploader идут и файлы из публичных форм сайта.
     */
    private const CODE_ALLOWED = [
        'css' => 'text/css',
        'js' => 'text/javascript',
    ];

    // Типы, для которых finfo часто возвращает application/octet-stream —
    // строгую проверку MIME по расширению для них не применяем.
    private const LENIENT_MIME = ['svg', 'woff2', 'woff', 'mp3', 'ogg', 'wav', 'aac', 'm4a', 'css', 'js'];

    /**
     * @param array $fileInput один элемент $_FILES, например $_FILES['file']
     * @return array файл-запись из таблицы files (с id)
     */
    public static function store(
        array $fileInput,
        string $accessType,
        ?int $uploadedBy,
        ?array $allowedExtensions = null,
        bool $allowCode = false
    ): array
    {
        if (($fileInput['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Ошибка загрузки файла.');
        }

        if (!is_uploaded_file($fileInput['tmp_name'])) {
            throw new RuntimeException('Некорректный файл.');
        }

        if ((int) $fileInput['size'] > self::MAX_SIZE_BYTES) {
            throw new RuntimeException('Файл превышает максимальный размер 20 МБ.');
        }

        return self::storeFromPath(
            (string) $fileInput['tmp_name'],
            (string) $fileInput['name'],
            (int) $fileInput['size'],
            $accessType,
            $uploadedBy,
            true,
            self::MAX_SIZE_BYTES,
            $allowedExtensions,
            $allowCode
        );
    }

    /**
     * Сохраняет файл из произвольного пути (используется загрузкой из $_FILES
     * и сборкой чанковой загрузки). Общая валидация, санитизация, оптимизация
     * и запись в БД.
     *
     * @param bool $isUploadedFile true если источник — временный файл PHP-загрузки
     * @return array файл-запись из таблицы files
     */
    public static function storeFromPath(
        string $sourcePath,
        string $originalName,
        int $size,
        string $accessType,
        ?int $uploadedBy,
        bool $isUploadedFile,
        int $maxSize = self::MAX_SIZE_BYTES,
        ?array $allowedExtensions = null,
        bool $allowCode = false
    ): array {
        if (!is_file($sourcePath)) {
            throw new RuntimeException('Файл не найден.');
        }
        if ($size > $maxSize) {
            throw new RuntimeException('Файл превышает максимальный размер ' . (int) round($maxSize / (1024 * 1024)) . ' МБ.');
        }

        $allowed = $allowCode ? self::ALLOWED + self::CODE_ALLOWED : self::ALLOWED;
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset($allowed[$extension])) {
            throw new RuntimeException('Недопустимый тип файла: .' . $extension);
        }
        if ($allowedExtensions !== null
            && !in_array($extension, array_map('strtolower', $allowedExtensions), true)) {
            throw new RuntimeException('Этот тип файла не разрешён для данного поля.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->file($sourcePath);
        $expectedMime = $allowed[$extension];
        if (!self::mimeMatches($extension, $detectedMime, $sourcePath)) {
            throw new RuntimeException('Содержимое файла не соответствует расширению.');
        }

        self::assertDiskSpace($accessType);

        $accessType = $accessType === 'protected' ? 'protected' : 'public';
        $storedName = self::generateSeoFileName($originalName, $extension);

        $basePath = $accessType === 'protected'
            ? Config::get('paths.protected_uploads')
            : Config::get('paths.public_uploads');

        if (!is_dir($basePath) && !mkdir($basePath, 0755, true) && !is_dir($basePath)) {
            throw new RuntimeException('Не удалось создать директорию для загрузки.');
        }

        $destination = rtrim((string) $basePath, '/') . '/' . $storedName;

        $moved = $isUploadedFile
            ? move_uploaded_file($sourcePath, $destination)
            : rename($sourcePath, $destination);
        if (!$moved) {
            throw new RuntimeException('Не удалось сохранить файл на диске.');
        }

        // Права выставляем явно. Файл из формы приходит через
        // move_uploaded_file() и получает права по umask, а вот файл, собранный
        // самим PHP (чанковая загрузка, импорт с YouTube или из WP), наследует
        // права временного файла — tempnam() создаёт его с 0600. На хостинге
        // статику отдаёт веб-сервер, и такой файл он прочитать не может:
        // картинка молча выходит битой и в админке, и на сайте.
        @chmod($destination, 0644);

        if ($extension === 'svg') {
            self::sanitizeSvgFile($destination);
        }
        if (in_array($extension, ['jpg', 'jpeg', 'png'], true) && self::compressionEnabled()) {
            self::optimizeImage($destination);
        }

        $accessToken = $accessType === 'protected' ? bin2hex(random_bytes(32)) : null;

        $id = FileEntry::create([
            'original_name' => $originalName,
            'stored_name' => $storedName,
            'mime_type' => $expectedMime,
            'size' => $size,
            'access_type' => $accessType,
            'access_token' => $accessToken,
            'uploaded_by' => $uploadedBy,
        ]);

        // Запись читаем обратно, а не собираем из тех же значений: у неё есть
        // поля, которые проставляет база (id, created_at).
        //
        // Отсутствие записи здесь — не «файла нет», а сбой вставки, и молча
        // отдавать `null` нельзя: метод объявлен возвращающим массив, поэтому
        // в файле со strict_types вызывающий получил бы TypeError вместо
        // объяснения. Случай не выдуманный: `FileEntry::create()` отдаёт
        // `lastInsertId()`, а он обнуляется, если между вставкой и чтением
        // успел пройти чужой запрос (см. в заметках грабли с
        // `bustPageCache()`), — тогда сюда приходит `findById(0)`.
        //
        // Файл с диска не убираем: если вставка на самом деле прошла, а
        // потерялся только идентификатор, удаление оставило бы строку в базе
        // без файла — это хуже, чем неучтённый файл, который подберёт чистка
        // медиатеки.
        $file = FileEntry::findById($id);
        if ($file === null) {
            throw new RuntimeException(
                'Файл сохранён на диске, но запись о нём не создана (id=' . $id . '). Повторите загрузку.'
            );
        }

        return $file;
    }

    /**
     * Генерирует читаемое ЧПУ-имя файла с транслитерацией и уникальным коротких суффиксом.
     * Например: «Заседание Кабинета 2026.jpg» -> «zasedanie-kabineta-2026-4a8f9b.jpg»
     */
    public static function generateSeoFileName(string $originalName, string $extension): string
    {
        $filename = pathinfo($originalName, PATHINFO_FILENAME);
        $slug = Slug::make($filename);

        if (mb_strlen($slug) > 45) {
            $slug = mb_substr($slug, 0, 45);
            $slug = rtrim($slug, '-');
        }

        if ($slug === '' || $slug === 'item') {
            $slug = 'file';
        }

        $hash = bin2hex(random_bytes(3));

        return $slug . '-' . $hash . '.' . strtolower($extension);
    }

    /**
     * Проверяет фактический MIME. Для MP4 разные версии libmagic возвращают
     * video/mp4, application/mp4 или octet-stream, поэтому дополнительно
     * проверяем сигнатуру ISO Base Media (box `ftyp`).
     */
    public static function mimeMatches(string $extension, string $detectedMime, string $path): bool
    {
        $extension = strtolower($extension);
        if (!isset(self::ALLOWED[$extension]) && !isset(self::CODE_ALLOWED[$extension])) {
            return false;
        }
        if (in_array($extension, self::LENIENT_MIME, true)) {
            // finfo у этих типов часто отвечает octet-stream, поэтому тип не
            // сверяется — сверяется подпись в начале файла. Без неё под
            // расширением .woff2 или .mp3 проходил любой файл, в том числе
            // HTML-страница, которую браузер при неверном типе ответа мог бы
            // и исполнить.
            return self::signatureMatches($extension, $path);
        }
        if ($extension !== 'mp4') {
            return $detectedMime === self::ALLOWED[$extension];
        }
        if (!in_array($detectedMime, ['video/mp4', 'application/mp4', 'application/octet-stream'], true)) {
            return false;
        }

        $header = @file_get_contents($path, false, null, 0, 12);

        return is_string($header) && strlen($header) >= 12 && substr($header, 4, 4) === 'ftyp';
    }

    /** Подпись бинарного файла по расширению; текстовые типы не сверяются. */
    private static function signatureMatches(string $extension, string $path): bool
    {
        $text = ['svg', 'css', 'js'];
        if (in_array($extension, $text, true)) {
            return true;
        }
        $head = @file_get_contents($path, false, null, 0, 12);
        if (!is_string($head) || strlen($head) < 4) {
            return false;
        }

        return match ($extension) {
            'woff2' => str_starts_with($head, 'wOF2'),
            'woff' => str_starts_with($head, 'wOFF'),
            'ogg' => str_starts_with($head, 'OggS'),
            'wav' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE',
            'm4a' => substr($head, 4, 4) === 'ftyp',
            // MP3 — тег ID3 или сразу кадр (11 единичных бит синхронизации).
            'mp3' => str_starts_with($head, 'ID3') || (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0),
            // AAC — ADTS (12 бит синхронизации) или ADIF.
            'aac' => str_starts_with($head, 'ADIF') || (ord($head[0]) === 0xFF && (ord($head[1]) & 0xF6) === 0xF0),
            default => false,
        };
    }

    /**
     * Санитизация SVG: удаляет опасные элементы и атрибуты (скрипты,
     * обработчики событий, javascript:-URI, внешние ссылки). Работает через
     * DOMDocument (нативное расширение, без сторонних зависимостей).
     */
    /**
     * Disk Space Guard: блокирует загрузку при нехватке свободного места на
     * диске, защищая сервер и БД от падения. Порог — максимум из 500 МБ и 5%
     * от общего объёма диска.
     */
    public static function assertDiskSpace(string $accessType): void
    {
        $dir = $accessType === 'protected'
            ? (string) Config::get('paths.protected_uploads')
            : (string) Config::get('paths.public_uploads');

        // Берём существующий родительский каталог для замера.
        $probe = $dir;
        while ($probe !== '' && !is_dir($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }

        $free = @disk_free_space($probe ?: '/');
        $total = @disk_total_space($probe ?: '/');
        if ($free === false || $total === false) {
            return; // не удалось определить — не блокируем
        }

        $threshold = max(self::MIN_FREE_BYTES, (int) ($total * self::MIN_FREE_RATIO));
        if ($free < $threshold) {
            Logger::warning(
                sprintf('Disk Space Guard: свободно %d Б при пороге %d Б — загрузка заблокирована.', $free, $threshold),
                ['free' => $free, 'threshold' => $threshold]
            );
            throw new RuntimeException('Недостаточно свободного места на сервере. Загрузка временно недоступна — освободите место.');
        }
    }

    /**
     * Создаёт WebP-версию и адаптивные разрешения (desktop/mobile) для
     * растрового изображения через нативный GD. Best-effort: любые ошибки
     * не мешают основной загрузке. Побочные файлы кладутся рядом:
     *   name.jpg -> name.webp (полный размер),
     *              name-1600.webp (desktop, если исходник шире),
     *              name-800.webp  (mobile).
     */
    /** Жёсткий предел разрешения для декодирования GD (~40 Мп). */
    private const MAX_IMAGE_PIXELS = 40_000_000;

    /** Запас памяти, который оставляем процессу после декодирования (байт). */
    private const MEMORY_HEADROOM = 16 * 1024 * 1024;

    /**
     * Переводит ini-значение (например «256M», «1G», «-1») в байты.
     * Чистая функция для Memory Limit Guard.
     */
    public static function parseIniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return PHP_INT_MAX; // без лимита
        }
        $unit = strtolower(substr($value, -1));
        $num = (int) $value;

        return match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => (int) $value,
        };
    }

    /**
     * Оценка памяти на декодирование картинки в GD: ~5 байт на пиксель
     * (truecolor RGBA + накладные расходы структуры).
     */
    public static function estimateImageMemory(int $width, int $height): int
    {
        return $width * $height * 5;
    }

    /**
     * Memory Limit Guard (getimagesize до декодирования): можно ли безопасно
     * создать GD-ресурс такого разрешения при заданных лимите и текущем
     * потреблении. Отдельные аргументы — для тестируемости без ini_set.
     */
    public static function imageDecodable(int $width, int $height, ?int $memoryLimit = null, ?int $memoryUsed = null): bool
    {
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_IMAGE_PIXELS) {
            return false;
        }
        $limit = $memoryLimit ?? self::parseIniBytes((string) ini_get('memory_limit'));
        $used = $memoryUsed ?? memory_get_usage(true);

        return self::estimateImageMemory($width, $height) <= $limit - $used - self::MEMORY_HEADROOM;
    }

    /**
     * Качество WebP из настроек производительности (40–95, по умолчанию 90).
     * Было 82: уменьшенная копия уже оптимизированного JPEG проходила второе
     * сжатие с потерями, и на фото это было видно.
     */
    public const WEBP_QUALITY_DEFAULT = 90;

    /**
     * Полноразмерная WebP-копия остаётся, только если она легче оригинала хотя
     * бы на эту долю. Иначе это второе сжатие уже оптимизированного файла:
     * выигрыша нет, а `<picture>` отдаёт браузеру копию вместо оригинала.
     */
    public const FULL_WEBP_MAX_RATIO = 0.75;

    /**
     * «Сжимать фотографии» («Производительность» → «Изображения»). Выключено —
     * загрузка хранит файл ровно таким, каким его прислали (без уменьшения
     * оригинала и без WebP-копий), а сайт отдаёт оригиналы и у старых снимков
     * (`Media::webpVariants`): иначе выключенная настройка меняла бы только
     * новые фото, а на старых оставалось бы пересжатие, ради которого её и
     * выключают. Цена — вес: на телефон уходит оригинал, а не копия 800px.
     */
    public const COMPRESS_SETTING = 'perf_image_compress';

    public static function compressionEnabled(): bool
    {
        try {
            return \App\Models\Setting::get(self::COMPRESS_SETTING, '1') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    private static function webpQuality(): int
    {
        try {
            $q = (int) \App\Models\Setting::get('perf_webp_quality', (string) self::WEBP_QUALITY_DEFAULT);
        } catch (\Throwable) {
            $q = self::WEBP_QUALITY_DEFAULT;
        }

        return max(40, min(95, $q));
    }

    /** Макс. ширина хранимого оригинала (px) из настроек, по умолчанию 2560. */
    /**
     * Ширина зажата снизу и сверху, но объявление `int` этого не сообщало, и
     * вызывающий (`imagecreatetruecolor`) обязан был предполагать ноль. Тип в
     * описании — это контракт, а не украшение: он же снимает находку анализатора.
     *
     * @return int<1200, 4000>
     */
    public static function originalMaxWidth(): int
    {
        try {
            $w = (int) \App\Models\Setting::get('perf_image_max_width', '2560');
        } catch (\Throwable) {
            $w = 2560;
        }

        return max(1200, min(4000, $w));
    }

    /** $downscaleOriginal=false используется для безопасной миграции старых файлов. */
    public static function optimizeImage(string $path, bool $downscaleOriginal = true): void
    {
        if (!extension_loaded('gd')) {
            return;
        }

        try {
            $info = @getimagesize($path);
            if ($info === false) {
                return;
            }
            [$width, $height] = $info;
            $type = $info[2];

            // Memory Limit Guard: фото экстремального разрешения (например,
            // 8000×6000 прямо с камеры) не декодируем — иначе Fatal Error
            // уронит запрос. Оригинал остаётся как есть, без WebP-версий.
            if (!self::imageDecodable((int) $width, (int) $height)) {
                Logger::warning('Image optimize пропущен: разрешение слишком велико для памяти', [
                    'file' => basename($path),
                    'width' => $width,
                    'height' => $height,
                    'memory_limit' => (string) ini_get('memory_limit'),
                ]);
                return;
            }

            $src = match ($type) {
                IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
                IMAGETYPE_PNG => @imagecreatefrompng($path),
                default => null,
            };
            if (!$src) {
                return;
            }

            if ($type === IMAGETYPE_PNG) {
                imagepalettetotruecolor($src);
                imagealphablending($src, true);
                imagesavealpha($src, true);
            }

            $base = preg_replace('/\.[^.]+$/', '', $path) ?? $path;
            $quality = self::webpQuality();

            // WebP полного размера — только если он заметно легче оригинала.
            // Уже оптимизированный снимок при пересжатии почти не худеет, зато
            // теряет качество, а браузер выбрал бы именно копию: источник
            // `<source type="image/webp">` в `<picture>` главнее `<img>`.
            // Без полной копии крупнейшим кандидатом остаётся сам оригинал.
            $fullWebp = $base . '.webp';
            self::writeWebp($src, $fullWebp, $quality);
            $originalBytes = @filesize($path);
            $webpBytes = @filesize($fullWebp);
            if ($originalBytes !== false && $webpBytes !== false
                && $webpBytes > $originalBytes * self::FULL_WEBP_MAX_RATIO) {
                @unlink($fullWebp);
            }

            // Адаптивные размеры — из общего списка (Media::VARIANT_WIDTHS),
            // от крупного к мелкому. Свой список здесь разъехался бы с тем, что
            // ждут подбор srcset, пакетная достройка и удаление вариантов.
            foreach (array_reverse(\App\Core\Media::VARIANT_WIDTHS) as $targetWidth) {
                if ($width <= $targetWidth) {
                    continue;
                }
                // Не меньше пикселя: у очень узкой картинки (например,
                // 2000×1) пересчёт давал ноль, и создание холста падало.
                $targetHeight = max(1, (int) round($height * ($targetWidth / $width)));
                $resized = imagecreatetruecolor($targetWidth, $targetHeight);
                if ($type === IMAGETYPE_PNG) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                }
                imagecopyresampled($resized, $src, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
                self::writeWebp($resized, $base . '-' . $targetWidth . '.webp', $quality);
            }

            // Даунскейл самого оригинала, если он неоправданно большой (фото
            // прямо с телефона — 4000–6000px). WebP-варианты уже созданы выше;
            // уменьшённый оригинал экономит вес страниц и место на диске, при
            // этом работает и там, где картинка задаётся через CSS background.
            $maxW = self::originalMaxWidth();
            if ($downscaleOriginal && $width > $maxW) {
                $newH = max(1, (int) round($height * ($maxW / $width)));
                $down = imagecreatetruecolor($maxW, $newH);
                if ($type === IMAGETYPE_PNG) {
                    imagealphablending($down, false);
                    imagesavealpha($down, true);
                }
                imagecopyresampled($down, $src, 0, 0, 0, 0, $maxW, $newH, $width, $height);
                if ($type === IMAGETYPE_JPEG) {
                    @imagejpeg($down, $path, 90);
                } else {
                    @imagepng($down, $path);
                }
            }
        } catch (\Throwable $e) {
            Logger::error('Image optimize failed: ' . $e->getMessage());
        }
    }

    /**
     * Ужимает JPEG/PNG/WebP до заданной ширины на месте. Нужен кадрам, которые сайт
     * скачал сам и показывает плиткой: настройка «Сжимать фотографии» бережёт
     * снимки редактора, а здесь оригинал на 4096px уходил бы в карточку 240px.
     * Не вышло уменьшить — файл остаётся прежним.
     *
     * @param int<1, max> $maxWidth
     */
    public static function limitWidth(string $path, int $maxWidth): bool
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] <= $maxWidth || !self::canLimitWidth($info[0], $info[1])) {
            return false;
        }
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };
        if ($src === false) {
            return false;
        }
        $height = max(1, (int) round($info[1] * ($maxWidth / $info[0])));
        $down = imagecreatetruecolor($maxWidth, $height);
        if ($info[2] !== IMAGETYPE_JPEG) {
            imagealphablending($down, false);
            imagesavealpha($down, true);
        }
        imagecopyresampled($down, $src, 0, 0, 0, 0, $maxWidth, $height, $info[0], $info[1]);
        // Через временный файл: оборванная запись не оставит битый кадр.
        $tmp = $path . '.tmp';
        $written = match ($info[2]) {
            IMAGETYPE_JPEG => @imagejpeg($down, $tmp, 88),
            IMAGETYPE_PNG => @imagepng($down, $tmp),
            default => @imagewebp($down, $tmp, self::webpQuality()),
        };
        if (!$written || (int) @filesize($tmp) === 0 || !@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        @chmod($path, 0644);
        clearstatcache(true, $path);

        return true;
    }

    public static function canLimitWidth(int $width, int $height): bool
    {
        return extension_loaded('gd') && self::imageDecodable($width, $height);
    }

    /**
     * Записывает webp-вариант и **сразу открывает его на чтение**.
     *
     * Файл, созданный самим PHP, получает права по umask — на части хостингов
     * это 0600, и веб-сервер такой файл не отдаёт. Оригинал снимка при этом
     * читается (ему `storeFromPath()` ставит 0644), а вариант — нет, и картинка
     * пропадает целиком: `<picture>` выбирает `<source type="image/webp"` по
     * типу, а НЕ по тому, загрузился ли он, и на `<img>` уже не откатывается —
     * посетитель видит alt-текст вместо фотографии. Проверено в Chromium:
     * недоступный источник даёт naturalWidth = 0.
     *
     * @param \GdImage $image
     */
    private static function writeWebp(\GdImage $image, string $file, int $quality): void
    {
        if (!@imagewebp($image, $file, $quality)) {
            return;
        }
        @chmod($file, 0644);
    }

    public static function sanitizeSvgFile(string $path): void
    {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            return;
        }

        $sanitized = self::sanitizeSvgString($content);
        file_put_contents($path, $sanitized);
    }

    /** Число без хвостовых нулей: 24.0 → «24», 24.5 → «24.5». */
    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }

    private const SVG_NS = 'http://www.w3.org/2000/svg';

    /**
     * Опасно ли значение атрибута SVG. Браузер выбрасывает из адреса
     * переводы строки и табуляцию, поэтому `java<перевод строки>script:`
     * для него — тот же `javascript:`; сравнивать можно только значение без
     * пробельных и управляющих символов. Ссылочным атрибутам разрешены
     * якорь внутри файла, http(s) и относительный путь — `data:` в ссылке
     * это вложенный документ, который санитайзер не видел.
     */
    public static function unsafeSvgValue(string $name, string $value): bool
    {
        $normalized = strtolower((string) preg_replace('/[\x00-\x20\x7F]+/', '', $value));
        foreach (['javascript:', 'vbscript:', 'data:text/html', 'data:application/xhtml', 'data:image/svg'] as $scheme) {
            if (str_contains($normalized, $scheme)) {
                return true;
            }
        }
        if (in_array($name, ['href', 'src'], true) && $normalized !== '' && $normalized[0] !== '#') {
            $scheme = (string) parse_url($normalized, PHP_URL_SCHEME);

            return $scheme !== '' && !in_array($scheme, ['http', 'https'], true)
                && !preg_match('#^data:image/(png|jpe?g|gif|webp);#', $normalized);
        }

        return false;
    }

    public static function sanitizeSvgString(string $svg): string
    {
        // Быстрая грубая очистка на случай, если DOM не сможет разобрать документ.
        $svg = preg_replace('#<\?php.*?\?>#is', '', $svg) ?? $svg;
        // BOM перед <?xml валит loadXML, и файл целиком заменялся заглушкой —
        // редактор видел «сохранено», а на сайте пусто. Редакторы дописывают
        // его молча, поэтому снимаем сами.
        $svg = preg_replace('/^\xEF\xBB\xBF/', '', $svg) ?? $svg;

        // DOCTYPE вырезаем целиком: объявления <!ENTITY ... SYSTEM "file://...">
        // — это XXE (чтение локальных файлов сервера), а рекурсивные внутренние
        // сущности — DoS («billion laughs»). Легитимному SVG DOCTYPE не нужен.
        // Сущности не разворачиваем (LIBXML_NOENT недопустим — он включает
        // подстановку внешних сущностей); осиротевшие &ref; после удаления
        // DOCTYPE валят loadXML, и документ заменяется безопасной заглушкой.
        $svg = preg_replace('/<!DOCTYPE\s[^>[]*(\[[^\]]*\])?[^>]*>/is', '', $svg) ?? $svg;

        $dangerousTags = ['script', 'foreignObject', 'iframe', 'embed', 'object', 'audio', 'video', 'animate', 'set', 'handler', 'listener'];

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        // LIBXML_NONET запрещает сетевые обращения при разборе.
        $loaded = $dom->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded || $dom->documentElement === null) {
            // Не удалось разобрать как XML — возвращаем безопасную заглушку.
            return '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';
        }

        // Корень обязан быть элементом SVG. Файл с расширением .svg браузер
        // отдаёт как image/svg+xml и разбирает как XML, а корень в
        // пространстве XHTML превращает его в обычную страницу — со своими
        // формами и ссылками, которых этот санитайзер не описывает.
        $root = $dom->documentElement;
        if ($root->namespaceURI !== self::SVG_NS || $root->localName !== 'svg') {
            return '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';
        }

        $xpath = new \DOMXPath($dom);

        // 1. Удаляем опасные элементы — и любой элемент не из пространства
        // SVG. Чужое пространство (XHTML, MathML) это готовая разметка
        // страницы внутри картинки; служебные узлы редакторов
        // (sodipodi, inkscape, RDF) на вывод не влияют, их потеря безвредна.
        foreach ($dangerousTags as $tag) {
            $nodes = iterator_to_array($dom->getElementsByTagName($tag));
            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
        }
        $foreign = $xpath->query('//*');
        if ($foreign !== false) {
            foreach (iterator_to_array($foreign) as $node) {
                if ($node instanceof \DOMElement && $node->namespaceURI !== self::SVG_NS) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }

        // 2. Чистим атрибуты у всех элементов.
        $allNodes = $xpath->query('//*');
        if ($allNodes !== false) {
            foreach ($allNodes as $node) {
                if (!$node instanceof \DOMElement) {
                    continue;
                }
                $attrs = iterator_to_array($node->attributes ?? []);
                foreach ($attrs as $attr) {
                    // Имя без префикса: префикс пространства имён выбирает
                    // автор файла (z:href работает так же, как xlink:href).
                    $name = strtolower($attr->localName ?? $attr->nodeName);

                    // Обработчики событий on* — удаляем целиком.
                    if (str_starts_with($name, 'on')) {
                        $node->removeAttribute($attr->nodeName);
                        continue;
                    }

                    if (self::unsafeSvgValue($name, $attr->nodeValue ?? '')) {
                        $node->removeAttribute($attr->nodeName);
                    }
                }
            }
        }

        // 3. Гарантируем viewBox. Без него SVG нечем масштабировать: как
        // CSS-маска (фирменная эмблема, --gov-emblem) он не отрисуется вовсе,
        // а в <img> с заданной высотой схлопывается по ширине.
        if (trim($root->getAttribute('viewBox')) === '') {
            $width = Emblem::length($root->getAttribute('width'));
            $height = Emblem::length($root->getAttribute('height'));
            if ($width !== null && $height !== null && $width > 0.0 && $height > 0.0) {
                $root->setAttribute('viewBox', '0 0 ' . self::number($width) . ' ' . self::number($height));
            }
        }

        $result = $dom->saveXML($dom->documentElement);

        return $result !== false ? $result : '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';
    }
}
