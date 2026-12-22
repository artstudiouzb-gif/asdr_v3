<?php

declare(strict_types=1);

namespace App\Controllers\Site;

use App\Core\ContentLanguageNotice;
use App\Core\AppUrl;
use App\Core\Config;
use App\Core\Fragment;
use App\Core\Input;
use App\Core\Locale;
use App\Core\OpenGraphHelper;
use App\Core\Redirect;
use App\Core\Slug;
use App\Core\View;
use App\Models\News;
use App\Models\NewsImage;
use App\Models\Setting;

final class NewsController
{
    public function index(): void
    {
        $lang = Locale::current();
        $page = Input::query()->int('page', 1, 1);

        // Рубрикатор по категориям. В адресе — slug, а не идентификатор:
        // ссылка остаётся читаемой и переживает пересоздание категории.
        $categories = News::publishedCategories($lang);
        $categorySlug = Input::query()->str('category');
        $categoryId = 0;
        foreach ($categories as $category) {
            if ((string) $category['slug'] === $categorySlug) {
                $categoryId = (int) $category['id'];
                break;
            }
        }
        if ($categoryId === 0) {
            $categorySlug = '';
        }

        // Архив по году и месяцу: значение из адреса сверяется с месяцами,
        // где новости есть, — чужое молча сбрасывается к ленте.
        $archive = News::publishedMonths($lang);
        ['year' => $year, 'month' => $month] = \App\Core\NewsArchive::selected(\App\Core\Input::query(), $archive);
        $period = \App\Core\NewsArchive::period($year, $month);

        $total = News::publishedCount($categoryId > 0 ? $categoryId : null, $lang, $period);

        // Композиция страницы одна и та же везде — и на первой, и в рубрике:
        // лента идёт группами «крупная плюс две компактные». Отдельной крупной
        // новости над сеткой больше нет, поэтому и особого размера первой
        // страницы тоже: размер задаёт ритм (App\Core\NewsFeedRhythm).
        $gridPageSize = \App\Core\NewsFeedRhythm::PAGE_SIZE;
        $pages = max(1, (int) ceil($total / $gridPageSize));
        $page = min($page, $pages);
        $perPage = $gridPageSize;
        $offset = ($page - 1) * $gridPageSize;

        $vars = [
            'items' => News::published($perPage, $offset, $lang, $categoryId > 0 ? $categoryId : null, $period),
            'page' => $page,
            'pages' => $pages,
            'categories' => $categories,
            'category' => $categorySlug,
            'archive' => $archive,
            'year' => $year,
            'month' => $month,
            // Заголовок, лид, SEO и блоки под лентой берутся из страницы,
            // назначенной шапкой раздела в админке (может не быть вовсе).
            'sectionPage' => \App\Core\SectionPage::render('news', $lang),
        ];

        // AJAX-фильтрация: тот же список, но без шапки и подвала.
        if (Fragment::wanted()) {
            Fragment::render('site/_news_list', $vars);
            return;
        }

        // Лента использует тот же feature-card interaction, что новости на
        // главной: общие рамка, акцентный край, hover и spotlight. Регистрация
        // news_feature заодно подключает стили .relnews-card, нужные контенту.
        \App\Core\AssetCollector::requireJs('news_feature');
        \App\Core\AssetCollector::requireCss('news-index-pagination', '/assets/css/news-index-pagination.css');

        View::render('site/news_index', $vars);
    }

    /**
     * RSS 2.0 лента последних новостей (стандарт для гос-сайтов и агрегаторов).
     */
    public function feed(): void
    {
        $lang = Locale::current();
        $items = News::published(30, 0, $lang);
        $base = AppUrl::base();
        $siteName = (string) Setting::get('site_name', 'ArtStudio');
        $selfUrl = $base . Locale::url('news/rss.xml', $lang);

        header('Content-Type: application/rss+xml; charset=UTF-8');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">' . "\n";
        echo '<channel>' . "\n";
        echo '  <title>' . htmlspecialchars($siteName . ' — ' . t('Новости'), ENT_XML1) . '</title>' . "\n";
        echo '  <link>' . htmlspecialchars($base . Locale::url('news', $lang), ENT_XML1) . '</link>' . "\n";
        echo '  <description>' . htmlspecialchars((string) Setting::get('default_meta_description', t('Новости')), ENT_XML1) . '</description>' . "\n";
        echo '  <language>' . htmlspecialchars($lang, ENT_XML1) . '</language>' . "\n";
        echo '  <atom:link href="' . htmlspecialchars($selfUrl, ENT_XML1) . '" rel="self" type="application/rss+xml"/>' . "\n";
        foreach ($items as $item) {
            $link = $base . Locale::url('news/' . $item['slug'], $lang);
            $pub = $item['published_at'] ? \App\Core\DateFormatter::format((string) $item['published_at'], DATE_RSS) : date(DATE_RSS);
            echo '  <item>' . "\n";
            echo '    <title>' . htmlspecialchars((string) $item['title'], ENT_XML1) . '</title>' . "\n";
            echo '    <link>' . htmlspecialchars($link, ENT_XML1) . '</link>' . "\n";
            echo '    <guid isPermaLink="true">' . htmlspecialchars($link, ENT_XML1) . '</guid>' . "\n";
            echo '    <pubDate>' . htmlspecialchars($pub, ENT_XML1) . '</pubDate>' . "\n";
            if (!empty($item['excerpt'])) {
                echo '    <description>' . htmlspecialchars((string) $item['excerpt'], ENT_XML1) . '</description>' . "\n";
            }
            echo '  </item>' . "\n";
        }
        echo '</channel>' . "\n";
        echo '</rss>' . "\n";
        exit;
    }

    /**
     * Скачивание всех фото новости одним zip-архивом (кнопка «Скачать все фото»).
     * В архив попадают только файлы из каталога публичных загрузок.
     * @param array<string, string> $params
     */
    public function photosZip(array $params): void
    {
        $lang = Locale::current();
        $news = News::findPublishedBySlug($params['slug'] ?? '', $lang);
        if (!$news || !class_exists(\ZipArchive::class)) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        // Архив собирается заново на каждый запрос — это десятки мегабайт
        // чтения и записи на shared-хостинге. Без предела частоты один
        // посетитель мог бы занять диск и процессор сайта целиком.
        if (!\App\Core\RateLimiter::throttle('news_photos_zip', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 10, 10)) {
            http_response_code(429);
            header('Retry-After: 600');
            echo t('Слишком много запросов. Повторите позже.');
            return;
        }

        $uploadsDir = rtrim((string) Config::get('paths.public_uploads', ''), '/');
        $uploadsUrl = rtrim((string) Config::get('paths.public_uploads_url', '/uploads/public'), '/');
        $paths = [];
        $cover = trim((string) ($news['image'] ?? ''));
        if ($cover !== '') {
            $paths[] = $cover;
        }
        foreach (NewsImage::forNews((int) $news['id']) as $img) {
            $paths[] = (string) $img['path'];
        }

        $files = [];
        foreach (array_unique($paths) as $url) {
            // Разрешаем только файлы из публичных загрузок; realpath отсекает выход из каталога.
            if ($uploadsDir === '' || strncmp($url, $uploadsUrl . '/', strlen($uploadsUrl) + 1) !== 0) {
                continue;
            }
            $file = realpath($uploadsDir . '/' . substr($url, strlen($uploadsUrl) + 1));
            if ($file !== false && strncmp($file, (string) realpath($uploadsDir), strlen((string) realpath($uploadsDir))) === 0 && is_file($file)) {
                $files[] = $file;
            }
        }
        if ($files === []) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'ndz');
        // Посетитель может закрыть вкладку посреди отдачи — тогда PHP
        // обрывает скрипт, и строка удаления после readfile() не выполнится.
        // Временные архивы копились бы в каталоге до конца диска.
        register_shutdown_function(static function () use ($tmp): void {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        });
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $i => $file) {
            $zip->addFile($file, sprintf('photo-%02d-%s', $i + 1, basename($file)));
        }
        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . rawurlencode((string) $news['slug']) . '-photos.zip"');
        header('Content-Length: ' . (string) filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /** @param array<string, string> $params */
    public function show(array $params): void
    {
        $lang = Locale::current();
        $requestedSlug = trim((string) ($params['slug'] ?? ''));
        $news = News::findPublishedBySlug($requestedSlug, $lang);

        if (!$news) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $canonicalSlug = (string) ($news['slug'] ?? '');
        if (($news['lang'] ?? '') === $lang && $canonicalSlug !== '' && !Slug::same($requestedSlug, $canonicalSlug)) {
            Redirect::to(Locale::url('news/' . $canonicalSlug, $lang), 301);
        }

        $available = News::availableLangs((int) $news['id']);
        if (ContentLanguageNotice::renderIfMissing($available, '/news/' . (string) $news['slug'])) {
            return;
        }

        News::incrementViews((int) $news['id']);
        // hreflang и переключатель — только языки с переводом этой новости.
        Locale::setContentLangs($available);
        Locale::setAlternatePaths(\App\Core\TranslationGroupHelper::publishedPaths('news', (int) $news['id'], 'news/'));
        $adjacent = News::adjacent($news, $lang);

        // Соседние новости показаны карточками внизу страницы, поэтому в
        // «Похожих» их нет, а виджет «Последние новости» здесь не выводится:
        // иначе одна и та же новость стояла на странице до трёх раз.
        $adjacentIds = array_map(
            static fn (?array $row): int => (int) ($row['id'] ?? 0),
            [$adjacent['prev'], $adjacent['next']]
        );
        $related = array_slice(array_values(array_filter(
            News::related((int) $news['id'], 6, $lang),
            static fn (array $row): bool => !in_array((int) $row['id'], $adjacentIds, true)
        )), 0, 4);

        $sidebar = \App\Core\WidgetRenderer::newsSidebar($news, $lang);
        $gallery = NewsImage::forNews((int) $news['id']);

        // Все фото новости публикуем в Open Graph массивом: обложка первой,
        // далее уникальные кадры галереи. Обычные соцсети смогут выбрать
        // превью, а отдельный page-only helper использует те же og:image
        // для нативного File[] share через системное меню устройства.
        $socialImages = [];
        $coverImage = News::getCoverImage($news);
        if ($coverImage !== null && trim($coverImage) !== '') {
            $socialImages[] = trim($coverImage);
        }
        foreach ($gallery as $image) {
            $path = trim((string) ($image['path'] ?? ''));
            if ($path !== '' && !in_array($path, $socialImages, true)) {
                $socialImages[] = $path;
            }
        }
        OpenGraphHelper::setAdditionalImages($socialImages);

        // Стили детальной новости (.newsdetail-*, .relnews-*) вынесены из
        // общего бандла: 42 КБ правил, нужных только здесь, приезжали на
        // каждую страницу сайта, включая главную.
        \App\Core\AssetCollector::requireThemePart('news_detail');
        // Нативное системное «Поделиться» может передать все файлы галереи,
        // в отличие от URL-share эндпоинтов отдельных соцсетей.
        \App\Core\AssetCollector::requireJs('news_share_gallery');
        // Миниатюры галереи должны использовать тот же рабочий responsive-
        // источник, что и большой кадр. Это особенно важно для импортированных
        // фото, у которых WebP-вариант уже есть, а исходник недоступен.
        \App\Core\AssetCollector::requireJs('news_gallery_thumbnails');

        View::render('site/news_show', [
            'news' => $news,
            'gallery' => $gallery,
            'related' => $related,
            'prevNews' => $adjacent['prev'],
            'nextNews' => $adjacent['next'],
            'sidebar' => $sidebar,
        ]);
    }
}
