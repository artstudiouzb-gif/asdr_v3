<?php

declare(strict_types=1);

namespace App\Core\BlockData;

use App\Core\HtmlSanitizer;
use App\Core\Icon;
use App\Core\InputBag;
use App\Core\TextProcessor;
use App\Core\UrlGuard;
use App\Core\Video;

/**
 * Данные блока из присланной формы: белый список полей каждого типа.
 *
 * Скалярные настройки приводит схема (`BlockFieldSchema`); здесь — только то,
 * что она не описывает: репитеры и значения, зависящие от соседнего поля.
 * Прежде это была одна ветка `switch` на 445 строк внутри контроллера: тип
 * нельзя было проверить без запроса, а правка одного соседствовала с сорока.
 */
final class BlockFormData
{
    /** Типы, у которых свой нормализатор; остальные — метод этого класса или только схема. */
    private const NORMALIZERS = [
        'testimonials' => TestimonialsBlockNormalizer::class,
        'collage' => CollageBlockNormalizer::class,
        'buttons' => ButtonsBlockNormalizer::class,
        'counters' => CountersBlockNormalizer::class,
        'subscribe' => SubscribeBlockNormalizer::class,
        'faq' => FaqBlockNormalizer::class,
        'contact_cards' => ContactCardsBlockNormalizer::class,
        'hero' => HeroBlockNormalizer::class,
        'icon_text' => IconTextBlockNormalizer::class,
    ];

    /** @return array<string, mixed> */
    public static function collect(string $type, InputBag $in, string $locale = 'ru'): array
    {
        if (isset(self::NORMALIZERS[$type])) {
            return (self::NORMALIZERS[$type])::normalize($in->all(), $locale);
        }

        return match ($type) {
            'text' => self::text($in, $locale),
            'html' => self::html($in),
            'slider' => self::slider($in, $locale),
            'form' => self::form($in, $locale),
            'columns' => self::columns($in, $locale),
            'tabs' => self::tabs($in, $locale),
            'team_list' => self::teamList($in, $locale),
            'news_latest' => self::newsLatest($in, $locale),
            'partners' => self::partners($in, $locale),
            'cards_grid', 'media_gallery' => self::cardsGrid($in, $locale, $type),
            'news_feature' => self::newsFeature($in, $locale),
            'news_docs' => self::newsDocs($in, $locale),
            'leader_card' => self::leaderCard($in, $locale),
            'bio_education' => self::bioEducation($in, $locale),
            'anchor_nav' => self::anchorNav($in, $locale),
            'stages' => self::stages($in, $locale),
            'text_image' => self::textImage($in, $locale),
            'docs_list' => self::docsList($in, $locale),
            'map_point' => self::mapPoint($in, $locale),
            'org_structure' => self::orgStructure($in, $locale),
            // Репитеров нет — весь набор описан схемой; незнакомый тип не сохраняет ничего.
            default => BlockFieldSchema::has($type) ? BlockFieldSchema::normalize($type, $in->all(), $locale) : [],
        };
    }

    /** @return array<string, mixed> */
    private static function text(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemTitle = trim((string) ($item['title'] ?? ''));
            if ($itemTitle === '') {
                continue;
            }
            $items[] = [
                'icon_svg' => Icon::cleanName($item['icon_svg'] ?? ''),
                'title' => TextProcessor::typographPlain($itemTitle, $locale),
            ];
        }
        $textData = BlockFieldSchema::normalize('text', $in->all(), $locale);
        $mediaType = $in->raw('media_type', 'none');
        $mediaType = in_array($mediaType, ['none', 'image', 'video', 'youtube'], true)
            ? $mediaType
            : 'none';
        $mediaVideo = BlockDataInput::safeMedia($in->raw('media_video', ''));
        $mediaYoutube = $in->str('media_youtube');
        // Тип медиа не выбран — выводим его из заполненного поля: у
        // вводного блока справа то, что редактор туда положил.
        if ($mediaType === 'none') {
            if (Video::youtubeId($mediaYoutube) !== null) {
                $mediaType = 'youtube';
            } elseif ($mediaVideo !== '') {
                $mediaType = 'video';
            } elseif ($textData['media_image'] !== '') {
                $mediaType = 'image';
            }
        }
        // Мимо схемы — только то, что схема не выражает (см. EXTRA).
        return array_merge($textData, [
            'items' => $items,
            'media_type' => $mediaType,
            'media_video' => $mediaVideo,
            'media_youtube' => Video::youtubeId($mediaYoutube) !== null ? $mediaYoutube : '',
            // Символ набирается редактором: подрезаем до одного знака —
            // в углу карточки стоит кавычка, а не строка текста.
            'quote_mark_text' => $in->str('quote_mark_text', '', 2),
        ]);
    }

    /** @return array<string, mixed> */
    private static function html(InputBag $in): array
    {
        // Даже супер-администратор сохраняет только безопасную
        // разметку: скрипты, inline-стили, on* и опасные URI запрещены.
        $rawHtml = $in->raw('html');
        return [
            'html' => HtmlSanitizer::sanitize($rawHtml),
        ];
    }

    /** @return array<string, mixed> */
    private static function slider(InputBag $in, string $locale): array
    {
        $slides = [];
        foreach ($in->array('slides') as $slide) {
            $image = trim((string) ($slide['image'] ?? ''));
            if ($image === '') {
                continue;
            }
            $slideUrl = trim((string) ($slide['url'] ?? ''));
            $slides[] = [
                'image' => $image,
                'alt' => trim((string) ($slide['alt'] ?? '')),
                'caption' => trim((string) ($slide['caption'] ?? '')),
                'url' => ($slideUrl !== '' && UrlGuard::isSafeLink($slideUrl)) ? $slideUrl : '',
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('slider', $in->all(), $locale),
            ['slides' => $slides]
        );
    }

    /** @return array<string, mixed> */
    private static function form(InputBag $in, string $locale): array
    {
        $formId = $in->int('form_id');
        return array_merge(
            BlockFieldSchema::normalize('form', $in->all(), $locale),
            // Форма — ссылка на запись в БД, поэтому мимо схемы.
            ['form_id' => $formId > 0 ? $formId : null]
        );
    }

    /** @return array<string, mixed> */
    private static function columns(InputBag $in, string $locale): array
    {
        $columnsData = BlockFieldSchema::normalize('columns', $in->all(), $locale);
        // Ширина колонок идёт мимо схемы: список допустимых пропорций
        // свой у каждого числа колонок, то есть значение зависит от
        // соседнего поля.
        $columnsData['ratio'] = \App\Core\ColumnRatio::normalize(
            $in->raw('ratio'),
            (int) $columnsData['columns']
        );
        return $columnsData;
    }

    /** @return array<string, mixed> */
    private static function tabs(InputBag $in, string $locale): array
    {
        // Содержимое вкладок — вложенные блоки, здесь только подписи.
        $tabItems = [];
        foreach ($in->array('items') as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tabTitle = BlockDataInput::plain($item, 'title', $locale);
            if ($tabTitle === '') {
                continue;
            }
            $tabItems[] = [
                'title' => $tabTitle,
                'icon' => Icon::cleanName($item['icon'] ?? ''),
                'text' => BlockDataInput::plain($item, 'text', $locale),
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('tabs', $in->all(), $locale),
            ['items' => array_slice($tabItems, 0, 10)]
        );
    }

    /** @return array<string, mixed> */
    private static function teamList(InputBag $in, string $locale): array
    {
        return array_merge(
            BlockFieldSchema::normalize('team_list', $in->all(), $locale),
            // Сектор — ссылка на запись в БД, поэтому мимо схемы.
            ['department' => $in->str('department')]
        );
    }

    /** @return array<string, mixed> */
    private static function newsLatest(InputBag $in, string $locale): array
    {
        return array_merge(
            BlockFieldSchema::normalize('news_latest', $in->all(), $locale),
            ['category' => max(0, $in->int('category'))]
        );
    }

    /** @return array<string, mixed> */
    private static function partners(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            $logo = trim((string) ($item['logo'] ?? ''));
            if ($logo === '') {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url !== '' && !UrlGuard::isSafeLink($url)) {
                $url = '';
            }
            $items[] = [
                'logo' => $logo,
                'name' => trim((string) ($item['name'] ?? '')),
                'url' => $url,
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('partners', $in->all(), $locale),
            ['items' => $items]
        );
    }

    /** @return array<string, mixed> */
    private static function cardsGrid(InputBag $in, string $locale, string $type): array
    {
        $collected = CardsGridBlockNormalizer::normalize($in->all(), $locale, $type);
        // Проекты собираются с обложками, поэтому вариант без фото им
        // не подходит; но выбор между текстом на фото и текстом под ним
        // остаётся за редактором. Это зависимость одного поля от
        // другого — схема такое не выражает.
        if (($collected['source'] ?? '') === 'projects'
            && !in_array($collected['variant'] ?? '', ['image', 'image_below'], true)
        ) {
            $collected['variant'] = 'image';
        }
        return $collected;
    }

    /** @return array<string, mixed> */
    private static function newsFeature(InputBag $in, string $locale): array
    {
        return array_merge(
            BlockFieldSchema::normalize('news_feature', $in->all(), $locale),
            ['category' => max(0, $in->int('category'))]
        );
    }

    /** @return array<string, mixed> */
    private static function newsDocs(InputBag $in, string $locale): array
    {
        $docs = [];
        foreach ($in->array('docs') as $doc) {
            $docTitle = trim((string) ($doc['title'] ?? ''));
            if ($docTitle === '') {
                continue;
            }
            $url = trim((string) ($doc['url'] ?? ''));
            if ($url !== '' && !UrlGuard::isSafeLink($url)) {
                $url = '';
            }
            $docs[] = [
                'title' => TextProcessor::typographPlain($docTitle, $locale),
                'meta' => trim((string) ($doc['meta'] ?? '')),
                'url' => $url,
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('news_docs', $in->all(), $locale),
            [
                'category' => max(0, $in->int('category')),
                'docs' => $docs,
            ]
        );
    }

    /** @return array<string, mixed> */
    private static function leaderCard(InputBag $in, string $locale): array
    {
        $facts = [];
        foreach ($in->array('items') as $item) {
            $label = trim((string) ($item['label'] ?? ''));
            $value = trim((string) ($item['value'] ?? ''));
            if ($label === '' && $value === '') {
                continue;
            }
            $facts[] = [
                'icon_svg' => Icon::cleanName($item['icon_svg'] ?? ''),
                'label' => TextProcessor::typographPlain($label, $locale),
                'value' => TextProcessor::typographPlain($value, $locale),
            ];
        }

        return array_merge(
            BlockFieldSchema::normalize('leader_card', $in->all(), $locale),
            ['items' => $facts]
        );
    }

    /** @return array<string, mixed> */
    private static function bioEducation(InputBag $in, string $locale): array
    {
        $collect = static function (string $key, array $fields) use ($in, $locale): array {
            $rows = [];
            foreach ($in->array($key) as $row) {
                $vals = [];
                $empty = true;
                foreach ($fields as $f) {
                    $v = trim((string) ($row[$f] ?? ''));
                    if ($v !== '') {
                        $empty = false;
                    }
                    $vals[$f] = $f === 'years' ? $v : TextProcessor::typographPlain($v, $locale);
                }
                if (!$empty) {
                    $rows[] = $vals;
                }
            }
            return $rows;
        };
        $collectWidgetIds = static function (string $key) use ($in): array {
            $ids = [];
            foreach ($in->array($key) as $rawId) {
                if (!is_scalar($rawId)) {
                    continue;
                }
                $id = (int) $rawId;
                if ($id > 0 && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
                if (count($ids) >= 12) {
                    break;
                }
            }
            return $ids;
        };
        $widgetsBefore = $collectWidgetIds('widgets_before');
        $widgetsAfter = array_values(array_diff(
            $collectWidgetIds('widgets_after'),
            $widgetsBefore
        ));
        return array_merge(
            BlockFieldSchema::normalize('bio_education', $in->all(), $locale),
            [
                'career' => $collect('career', ['years', 'text']),
                'edu_items' => $collect('edu_items', ['years', 'title', 'org']),
                'widgets_before' => $widgetsBefore,
                'widgets_after' => $widgetsAfter,
            ]
        );
    }

    /** @return array<string, mixed> */
    private static function anchorNav(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            $label = trim((string) ($item['label'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            if ($label === '') {
                continue;
            }
            // Разрешаем якоря #... и обычные безопасные ссылки.
            if ($url !== '' && $url[0] !== '#' && !UrlGuard::isSafeLink($url)) {
                $url = '';
            }
            $items[] = ['label' => TextProcessor::typographPlain($label, $locale), 'url' => $url !== '' ? $url : '#'];
        }
        return array_merge(
            BlockFieldSchema::normalize('anchor_nav', $in->all(), $locale),
            ['items' => $items]
        );
    }

    /** @return array<string, mixed> */
    private static function stages(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            $year = trim((string) ($item['year'] ?? ''));
            $itemTitle = trim((string) ($item['title'] ?? ''));
            $itemText = trim((string) ($item['text'] ?? ''));
            // Событие вертикального списка состоит из года и описания —
            // заголовка у него может не быть вовсе, и проверка «год или
            // заголовок» выбрасывала бы такие строки молча.
            if ($year === '' && $itemTitle === '' && $itemText === '') {
                continue;
            }
            $items[] = [
                'year' => $year,
                'stage' => trim((string) ($item['stage'] ?? '')),
                'title' => TextProcessor::typographPlain($itemTitle, $locale),
                // Текст события — короткая разметка мини-редактора: абзацы,
                // выделение, ссылка и списки (тот же набор, что у лида).
                'text' => TextProcessor::process(HtmlSanitizer::sanitizeLead($itemText), $locale),
                'status' => in_array($item['status'] ?? '', ['done', 'active', 'planned'], true) ? $item['status'] : 'planned',
                'status_text' => trim((string) ($item['status_text'] ?? '')),
                'url' => BlockDataInput::safeLink($item['url'] ?? ''),
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('stages', $in->all(), $locale),
            ['items' => $items]
        );
    }

    /** @return array<string, mixed> */
    private static function textImage(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            $label = trim((string) ($item['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $iconSvg = Icon::cleanName($item['icon_svg'] ?? '');
            $items[] = ['icon_svg' => $iconSvg, 'label' => TextProcessor::typographPlain($label, $locale)];
        }
        return array_merge(
            BlockFieldSchema::normalize('text_image', $in->all(), $locale),
            ['items' => $items]
        );
    }

    /** @return array<string, mixed> */
    private static function docsList(InputBag $in, string $locale): array
    {
        $items = [];
        foreach ($in->array('items') as $item) {
            $itemTitle = trim((string) ($item['title'] ?? ''));
            if ($itemTitle === '') {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if ($url !== '' && !UrlGuard::isSafeLink($url)) {
                $url = '';
            }
            $cover = trim((string) ($item['cover'] ?? ''));
            if ($cover !== '' && !UrlGuard::isSafeMedia($cover)) {
                $cover = '';
            }
            // Версии файла по языкам: только активные языки и только
            // безопасные адреса. Пустые не храним — «нет перевода» и
            // «пустая строка» на выводе значат одно и то же.
            $files = [];
            $fileLabels = [];
            $sentFiles = is_array($item['files'] ?? null) ? $item['files'] : [];
            $sentLabels = is_array($item['file_labels'] ?? null) ? $item['file_labels'] : [];
            foreach (\App\Models\Language::activeCodes() as $code) {
                $fileUrl = trim((string) ($sentFiles[$code] ?? ''));
                if ($fileUrl !== '' && UrlGuard::isSafeLink($fileUrl)) {
                    $files[$code] = $fileUrl;
                    // Название ссылки без файла не храним: подписывать нечего.
                    $fileLabel = self::linkLabel($sentLabels[$code] ?? '');
                    if ($fileLabel !== '') {
                        $fileLabels[$code] = $fileLabel;
                    }
                }
            }
            $description = trim((string) ($item['description'] ?? ''));
            $items[] = [
                'title' => TextProcessor::typographPlain($itemTitle, $locale),
                // Описание из мини-редактора: та же разметка, что у
                // лида (абзацы, выделение, списки, ссылки).
                'description' => $description !== ''
                    ? TextProcessor::process(HtmlSanitizer::sanitizeLead($description), $locale)
                    : '',
                'cover' => $cover,
                'meta' => trim((string) ($item['meta'] ?? '')),
                'url' => $url,
                'link_label' => $url !== '' ? self::linkLabel($item['link_label'] ?? '') : '',
                'files' => $files,
                'file_labels' => $fileLabels,
                // Реквизиты акта: показываются только в варианте
                // «Правовые акты», в остальных лежат про запас.
                'number' => trim((string) ($item['number'] ?? '')),
                'date' => trim((string) ($item['date'] ?? '')),
                // Дата добавления: новому документу форма подставляет
                // сегодняшнюю, редактор правит её календарём. Пусто —
                // дата на сайте не выводится.
                'added' => \App\Core\DocumentPresenter::isoDate($item['added'] ?? ''),
                // Пусто — как в настройке блока.
                'open_as' => in_array($item['open_as'] ?? '', \App\Core\PdfViewer::VIEWS, true) ? (string) $item['open_as'] : '',
            ];
        }
        return array_merge(
            BlockFieldSchema::normalize('docs_list', $in->all(), $locale),
            ['items' => $items, 'content_type' => $in->int('content_type', 0, 0)]
        );
    }

    /** @return array<string, mixed> */
    private static function mapPoint(InputBag $in, string $locale): array
    {
        return array_merge(
            BlockFieldSchema::normalize('map_point', $in->all(), $locale),
            // Адрес карты принимается и ссылкой, и целым тегом <iframe>.
            ['embed_url' => \App\Core\MapEmbedUrl::normalize($in->str('embed_url'))]
        );
    }

    /** @return array<string, mixed> */
    private static function orgStructure(InputBag $in, string $locale): array
    {
        $branches = [];
        foreach ($in->array('branches') as $branch) {
            $bTitle = trim((string) ($branch['title'] ?? ''));
            $bName = trim((string) ($branch['name'] ?? ''));
            $bUnits = trim((string) ($branch['units'] ?? ''));
            if ($bTitle === '' && $bName === '' && $bUnits === '') {
                continue;
            }
            $branchUrl = trim((string) ($branch['url'] ?? ''));
            if ($branchUrl !== '' && !UrlGuard::isSafeLink($branchUrl)) {
                $branchUrl = '';
            }
            $branches[] = [
                'title' => TextProcessor::typographPlain($bTitle, $locale),
                'name' => trim($bName),
                'url' => $branchUrl,
                'units' => $bUnits,
            ];
        }
        // Построчные поля сохраняются как есть: типографика съела бы
        // служебные маркеры разметки («- группа», «* проектный офис»).
        return array_merge(
            BlockFieldSchema::normalize('org_structure', $in->all(), $locale),
            ['branches' => $branches]
        );
    }

    /**
     * Название ссылки документа: одна строка без разметки и не длиннее
     * кнопки — подпись в 80 знаков разорвала бы ряд файлов.
     */
    private static function linkLabel(mixed $value): string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_string($value) ? $value : '')));

        return mb_substr($label, 0, 60);
    }
}
