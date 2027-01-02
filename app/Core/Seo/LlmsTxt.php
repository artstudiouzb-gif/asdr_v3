<?php

declare(strict_types=1);

namespace App\Core\Seo;

use App\Core\Database;
use App\Core\Lang;
use App\Core\Locale;
use App\Core\Logger;
use App\Core\SeoHelper;
use App\Core\UzLatin;
use App\Models\Language;
use App\Models\MenuItem;
use App\Models\Setting;

/**
 * `/llms.txt` — путеводитель по сайту для языковых моделей (llmstxt.org):
 * чей это сайт, какие в нём разделы, что опубликовано последним.
 *
 * Своего содержания у файла нет: разделы — пункты меню, материалы — индекс
 * поиска (`search_index`), то есть только опубликованное и с готовыми
 * анонсами. Набранный руками файл разъехался бы с сайтом при первой правке.
 * Индекс пуст — остаются шапка, меню и служебные адреса.
 *
 * Язык — основной: у файла один адрес, а версии на других языках названы
 * ссылками на их главные страницы.
 */
final class LlmsTxt
{
    private const NEWS_LIMIT = 15;
    private const DOCUMENTS_LIMIT = 50;
    private const NOTE_LIMIT = 200;

    /**
     * Документы блоков и записи каталогов с файлом: издание заводят и так, и
     * так. Каталоги без файлов (мероприятия, вакансии) документами не являются.
     */
    private const DOCUMENTS = "(entity = 'document' OR (entity = 'entry' AND EXISTS (
        SELECT 1 FROM content_entries e JOIN content_type_fields f ON f.type_id = e.type_id
         WHERE e.id = search_index.entity_id AND f.field_type = 'file'
           AND JSON_UNQUOTE(JSON_EXTRACT(e.data, CONCAT('$.\"', f.name, '\"'))) LIKE '%/%')))";

    public static function build(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');
        $lang = Language::defaultCode();
        $line = static fn (string $text): string => self::plain($text, $lang);

        $name = $line(Setting::getLocalized('site_name', $lang));
        $out = '# ' . ($name !== '' ? $name : $base) . "\n\n";
        $description = $line(Setting::get('default_meta_description', ''));
        if ($description !== '') {
            $out .= '> ' . $description . "\n\n";
        }

        $contacts = array_filter([
            $line(Setting::getLocalized('contact_address', $lang)),
            $line(Setting::get('contact_phone', '') ?: Setting::get('site_phone', '')),
            $line(Setting::get('contact_email', '') ?: Setting::get('site_email', '')),
        ], static fn (string $value): bool => $value !== '');
        if ($contacts !== []) {
            $out .= Lang::t('Контакты', $lang) . ': ' . implode(', ', $contacts) . "\n\n";
        }

        $seen = [];
        $out .= self::section(Lang::t('Разделы', $lang), self::menu($base, $lang), $seen);
        $documents = self::indexed($base, $lang, self::DOCUMENTS, self::DOCUMENTS_LIMIT);
        $out .= self::section(Lang::t('Документы', $lang), $documents, $seen);
        $news = self::indexed($base, $lang, "entity = 'news'", self::NEWS_LIMIT);
        $out .= self::section(Lang::t('Последние новости', $lang), $news, $seen);

        $languages = [];
        foreach (Language::active() as $language) {
            if (!Language::isPublic($language)) {
                continue;
            }
            $code = (string) $language['code'];
            $languages[] = [
                'title' => $line((string) ($language['name'] ?? '')) ?: $code,
                'url' => $base . Locale::url('/', $code),
                'note' => '',
            ];
        }
        if (count($languages) > 1) {
            // Главная основного языка стоит и в меню — здесь она нужна тоже.
            $fresh = [];
            $out .= self::section(Lang::t('Языки', $lang), $languages, $fresh);
        }

        // «Optional» — имя раздела из самого формата: его модель пропускает,
        // когда места мало. Поэтому он не переводится.
        $out .= self::section('Optional', [
            ['title' => 'Sitemap', 'url' => $base . '/sitemap.xml', 'note' => ''],
            ['title' => 'RSS', 'url' => $base . '/rss.xml', 'note' => ''],
            ['title' => 'Open data', 'url' => $base . '/opendata', 'note' => ''],
        ], $seen);

        return rtrim($out) . "\n";
    }

    /**
     * @param list<array{title: string, url: string, note: string}> $links
     * @param array<string, true> $seen адреса, уже названные в файле
     */
    private static function section(string $title, array $links, array &$seen): string
    {
        $list = '';
        foreach ($links as $link) {
            if ($link['title'] === '' || $link['url'] === '' || isset($seen[$link['url']])) {
                continue;
            }
            $seen[$link['url']] = true;
            $list .= '- [' . strtr($link['title'], ['[' => '(', ']' => ')']) . ']('
                . strtr($link['url'], [' ' => '%20', '(' => '%28', ')' => '%29']) . ')'
                . ($link['note'] !== '' ? ': ' . $link['note'] : '') . "\n";
        }

        return $list === '' ? '' : '## ' . $title . "\n\n" . $list . "\n";
    }

    /**
     * Пункты меню с подпунктами. Внешние ссылки, якоря и пункты-заголовки без
     * адреса не идут: путеводитель — по этому сайту.
     *
     * @return list<array{title: string, url: string, note: string}>
     */
    private static function menu(string $base, string $lang): array
    {
        $notes = self::notes($lang);
        $links = [];
        foreach (MenuItem::activeForLang($lang) as $item) {
            foreach ([$item, ...($item['children'] ?? [])] as $entry) {
                $url = MenuItem::resolveUrl($entry, $lang);
                if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
                    continue;
                }
                $links[] = [
                    'title' => self::plain((string) $entry['title'], $lang),
                    'url' => $base . $url,
                    'note' => self::plain($notes[$url] ?? '', $lang),
                ];
            }
        }

        return $links;
    }

    /**
     * Анонсы страниц по адресу — пояснения к пунктам меню.
     *
     * @return array<string, string>
     */
    private static function notes(string $lang): array
    {
        $notes = [];
        foreach (self::rows("entity IN ('page', 'project')", $lang, 500) as $row) {
            $notes[(string) $row['url']] = (string) $row['excerpt'];
        }

        return $notes;
    }

    /** @return list<array{title: string, url: string, note: string}> */
    private static function indexed(string $base, string $lang, string $where, int $limit): array
    {
        $links = [];
        foreach (self::rows($where, $lang, $limit) as $row) {
            $url = (string) $row['url'];
            $links[] = [
                'title' => self::plain((string) $row['title'], $lang),
                'url' => str_starts_with($url, '/') && !str_starts_with($url, '//') ? $base . $url : $url,
                'note' => self::plain((string) $row['excerpt'], $lang),
            ];
        }

        return $links;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string $where, string $lang, int $limit): array
    {
        try {
            $stmt = Database::pdo()->prepare(
                "SELECT title, url, excerpt FROM search_index
                  WHERE $where AND lang = :lang AND (visible_from IS NULL OR visible_from <= NOW())
                  ORDER BY sort_date DESC, id DESC LIMIT " . $limit
            );
            $stmt->execute([':lang' => $lang]);

            return Database::rows($stmt);
        } catch (\PDOException $e) {
            // Индекс производный: без него файл короче, но не сломан.
            Logger::swallowed('llms.txt: индекс поиска недоступен', $e);

            return [];
        }
    }

    /** Одна строка текста в том написании, которое показывает сайт. */
    private static function plain(string $text, string $lang): string
    {
        $text = SeoHelper::describe([$text], '', self::NOTE_LIMIT);

        return $lang === 'uz' && UzLatin::enabled() ? UzLatin::text($text) : $text;
    }
}
