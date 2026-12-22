<?php

declare(strict_types=1);

namespace App\Core\BlockData;

use App\Core\AdminUi;
use App\Core\HtmlSanitizer;
use App\Core\Icon;
use App\Core\MediaPosition;
use App\Core\TextProcessor;

/**
 * Схемы настроек блоков: одно описание поля вместо четырёх его копий.
 *
 * Тип, попавший сюда, получает умолчания, поле формы и нормализацию из одного
 * места (см. `Field`). Шаблон такого блока обязан читать `$data` как есть:
 * значение уже проверено, повторный `in_array()` в шаблоне — это вторая копия
 * списка, которая рано или поздно разойдётся с первой.
 *
 * Переезд типов постепенный: пока схемы нет, тип живёт по-старому
 * (`BlockTypeRegistry::BASE_DEFAULTS` + рукописное поле формы + метод
 * `BlockFormData`).
 *
 * Схема описывает **скалярные** настройки. Мимо неё идут:
 * репитеры (`items` — у строки свой набор полей) и значения, зависящие от
 * другого поля (ширина колонок зависит от их числа). Их умолчания перечислены
 * в EXTRA, а сборка остаётся явной.
 */
final class BlockFieldSchema
{
    /** @var array<string, array<string, mixed>> ключи типа, собираемые мимо схемы */
    private const EXTRA = [
        'columns' => ['ratio' => ''],
        'tabs' => ['items' => []],
        'partners' => ['items' => []],
        'testimonials' => ['items' => []],
        'faq' => ['items' => []],
        'docs_list' => ['items' => [], 'content_type' => 0],
        'stages' => ['items' => []],
        'contact_cards' => ['items' => []],
        // Положение иконки у «Иконка и текст» зависит от выравнивания: у
        // блоков, сохранённых до появления поля, пустое значение означает
        // «над текстом при выравнивании по центру, иначе слева». Схема такую
        // связь не выражает, поэтому поле собирается отдельно.
        'icon_text' => ['items' => [], 'icon_position' => ''],
        'slider' => ['slides' => []],
        'counters' => ['items' => []],
        'cards_grid' => ['items' => []],
        'media_gallery' => ['items' => []],
        // Рубрика — ссылка на запись в БД, а не список в коде: перечислять её
        // значения схеме неоткуда, а спрашивать базу на каждом рендере страницы
        // ради одной проверки незачем.
        'news_latest' => ['category' => 0],
        'news_feature' => ['category' => 0],
        'news_docs' => ['category' => 0, 'docs' => []],
        // Адрес карты принимается и ссылкой, и целым тегом <iframe>: разбор
        // делает MapEmbedUrl, у схемы такого вида поля нет.
        'map_point' => ['embed_url' => ''],
        'text_image' => ['items' => []],
        'anchor_nav' => ['items' => []],
        // Сектор — ссылка на запись в БД (список секторов собирается по
        // команде), поэтому собирается отдельно.
        'team_list' => ['department' => ''],
        'org_structure' => ['branches' => []],
        'leader_card' => ['items' => []],
        'bio_education' => [
            'career' => [], 'edu_items' => [], 'widgets_before' => [], 'widgets_after' => [],
        ],
        // Элементы коллажа разнотипны: набор полей зависит от значения
        // соседнего поля «Тип элемента», а схема такую связь не выражает.
        'collage' => ['items' => []],
        // Кнопки: у элемента свой вид, и набор полей зависит от него не больше,
        // чем у любого репитера — схема репитеров не описывает.
        'buttons' => ['items' => []],
        // Форма — ссылка на запись в БД (раздел «Формы»), как рубрика у блоков
        // новостей: перечислять её значения схеме неоткуда.
        'form' => ['form_id' => null],
        // «Текст»: пункты — репитер; тип медиа выводится из соседних полей,
        // если редактор его не выбрал; видео выбирается из медиатеки своим
        // пикером (поле картинки видео не покажет); ссылка YouTube принимается
        // только разбираемой; символ кавычки хранится как набран, без
        // типографа — иначе прямая кавычка сама превращалась бы в «ёлочку».
        'text' => [
            'items' => [],
            'media_type' => 'none',
            'media_video' => '',
            'media_youtube' => '',
            'quote_mark_text' => "\u{201c}",
        ],
    ];

    /**
     * Типы на схеме, в порядке показа. Поля каждого — в `schema/<тип>.php`:
     * одним списком на полторы тысячи строк они читались хуже, чем искались, а
     * страница с двумя блоками собирала описания всех типов сразу.
     *
     * @var list<string>
     */
    private const TYPES = [
        'columns', 'text', 'form', 'tabs', 'partners',
        'testimonials', 'faq', 'docs_list', 'stages', 'projects_list',
        'subscribe', 'slider', 'contact_cards', 'icon_text', 'cta',
        'counters', 'collage', 'divider', 'buttons', 'chart',
        'instagram_feed', 'embed', 'image', 'table', 'cards_grid',
        'media_gallery', 'news_latest', 'news_feature', 'news_docs', 'map_point',
        'text_image', 'anchor_nav', 'team_list', 'leader_card', 'org_structure',
        'bio_education',
    ];

    /** @var array<string, array<string, Field>> */
    private static array $cache = [];

    /** Выравнивание по высоте одной колонки контейнера «Колонки». */
    public static function columnValign(string $label): Field
    {
        return Field::enum($label, [
            'inherit' => 'Как у всех колонок',
            'top' => 'Сверху',
            'center' => 'По центру',
            'bottom' => 'Снизу',
        ], 'inherit')->group('Выравнивание отдельных колонок по высоте');
    }

    /** @return array<string, array<string, Field>> */
    public static function all(): array
    {
        $all = [];
        foreach (self::TYPES as $type) {
            $all[$type] = self::fields($type);
        }

        return $all;
    }

    public static function has(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /** @return array<string, Field> */
    public static function fields(string $type): array
    {
        // Имя файла — только из закрытого списка: тип приходит и из формы.
        if (!self::has($type)) {
            return [];
        }

        return self::$cache[$type] ??= require __DIR__ . '/schema/' . $type . '.php';
    }

    /**
     * Умолчания типа: поля схемы плюс то, что собирается мимо неё.
     *
     * @return array<string, mixed>
     */
    public static function defaults(string $type): array
    {
        $defaults = [];
        foreach (self::fields($type) as $key => $field) {
            $defaults[$key] = $field->default;
            $companion = $field->companionKey($key);
            if ($companion !== null) {
                $defaults[$companion] = $field->default;
            }
        }

        return array_merge($defaults, self::EXTRA[$type] ?? []);
    }

    /**
     * Присланное формой значение каждого поля схемы. Ключи мимо схемы
     * (репитеры, зависимые значения) добавляет вызывающий код.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function normalize(string $type, array $post, string $locale): array
    {
        $data = [];
        foreach (self::fields($type) as $key => $field) {
            $name = $field->inputName($key);
            $data[$key] = match ($field->kind) {
                'enum' => BlockDataInput::enum($post, $name, array_keys($field->options), (string) $field->default),
                'int' => BlockDataInput::int($post, $name, (int) $field->min, $field->max ?? PHP_INT_MAX, (int) $field->default),
                // Пустая строка приводится к нулю, а ноль бывает законным
                // значением набора («Колонок: автоматически»), поэтому наличие
                // присланного проверяется отдельно от набора: иначе форма без
                // этого поля читала бы ключ, которого нет.
                'int_choice' => is_scalar($post[$name] ?? null)
                    && isset($field->options[(int) (string) $post[$name]])
                        ? (int) $post[$name]
                        : (int) $field->default,
                'bool' => !empty($post[$name]),
                'text', 'textarea' => BlockDataInput::plain($post, $name, $locale),
                'richtext' => TextProcessor::process(
                    HtmlSanitizer::sanitizeText(is_scalar($post[$name] ?? null) ? (string) $post[$name] : ''),
                    $locale
                ),
                'url' => BlockDataInput::safeLink($post[$name] ?? ''),
                'media' => BlockDataInput::safeMedia($post[$name] ?? ''),
                'icon' => Icon::cleanName($post[$name] ?? ''),
                'color' => BlockDataInput::optionalColor($post, $name),
                'media_position' => MediaPosition::normalize($post[$name] ?? null),
                default => $field->default,
            };
            $companion = $field->companionKey($key);
            if ($companion !== null) {
                $data[$companion] = MediaPosition::normalize($post[$companion] ?? null);
            }
        }

        return $data;
    }

    /**
     * Сохранённые данные, приведённые к схеме: значение вне списка или вне
     * границ заменяется умолчанием.
     *
     * Вызывается на выводе, а не только при сохранении: `data` блока приезжает
     * и из старых записей, и из загруженного файла шаблона страницы, где
     * проверены только ключи. Благодаря этому шаблон блока читает значение как
     * есть — вторая копия списка допустимых значений ему не нужна.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function apply(string $type, array $data): array
    {
        foreach (self::fields($type) as $key => $field) {
            $value = $data[$key] ?? $field->default;
            $data[$key] = match ($field->kind) {
                'enum' => isset($field->options[is_scalar($value) ? (string) $value : ''])
                    ? (string) $value
                    : (string) $field->default,
                'int' => max((int) $field->min, min($field->max ?? PHP_INT_MAX, is_numeric($value) ? (int) $value : (int) $field->default)),
                'int_choice' => isset($field->options[is_numeric($value) ? (int) $value : -1])
                    ? (int) $value
                    : (int) $field->default,
                'bool' => (bool) $value,
                'media' => BlockDataInput::safeMedia($value),
                // Ссылка проверяется и на выводе: загруженный файл шаблона
                // страницы сверяет только ключи, и `javascript:` из него дошёл
                // бы до href — чужой код на публичной странице.
                'url' => BlockDataInput::safeLink($value),
                'icon' => Icon::cleanName($value),
                'color' => preg_match('/^#[0-9a-f]{6}$/i', is_scalar($value) ? (string) $value : '') === 1
                    ? strtolower((string) $value)
                    : '',
                'media_position' => MediaPosition::normalize($value),
                // Форматируемый текст чистится и на выводе: в data блока он
                // мог попасть из старой записи или из файла шаблона страницы,
                // а шаблоны печатают его как разметку.
                'richtext' => HtmlSanitizer::sanitizeText(is_scalar($value) ? (string) $value : ''),
                default => is_scalar($value) ? (string) $value : '',
            };
            $companion = $field->companionKey($key);
            if ($companion !== null) {
                $data[$companion] = MediaPosition::normalize($data[$companion] ?? null);
            }
        }

        return $data;
    }

    /**
     * Поля формы блока. Разметка та же, что у рукописных полей: класс
     * `form-field`, подпись, подсказка и `data-field-when` для полей,
     * применимых не ко всем вариантам.
     *
     * У типов, где список повторяющихся строк стоит посреди настроек
     * («Карточка руководителя», «Биография и образование»), форма зовёт метод
     * несколько раз, перечисляя ключи: `$only`. Полноту такого разбиения
     * сторожит тест — иначе поле молча исчезло бы из редактора.
     *
     * @param array<string, mixed> $data сохранённые значения блока
     * @param list<string> $only только эти поля; пусто — все
     */
    public static function formHtml(string $type, array $data, array $only = []): string
    {
        $rows = [];
        $colorRun = '';
        $colorGroup = '';

        foreach (self::fields($type) as $key => $field) {
            if ($only !== [] && !in_array($key, $only, true)) {
                continue;
            }
            // Соседние настройки цвета встают в один ряд — так они свёрстаны в
            // остальной админке, и пара «фон / текст» читается как пара. Ряд
            // закрывается на первом же поле другого вида или другой группы.
            if ($field->kind === 'color') {
                if ($colorRun !== '' && $colorGroup !== $field->group) {
                    $rows[] = self::colorRow($colorRun, $colorGroup);
                    $colorRun = '';
                }
                $colorGroup = $field->group;
                $colorRun .= self::fieldHtml($key, $field, $data);
                continue;
            }
            if ($colorRun !== '') {
                $rows[] = self::colorRow($colorRun, $colorGroup);
                $colorRun = '';
                $colorGroup = '';
            }
            $rows[] = ['group' => $field->group, 'when' => $field->when, 'html' => self::fieldHtml($key, $field, $data)];
        }
        if ($colorRun !== '') {
            $rows[] = self::colorRow($colorRun, $colorGroup);
        }

        return $rows === [] ? '' : '<div class="bf-fields">' . self::groupedHtml($rows) . '</div>';
    }

    /**
     * Ряд полей цвета: своя строка внутри сетки формы.
     *
     * @return array{group:string, when:array{field:string, values:list<string|int>}|null, html:string}
     */
    private static function colorRow(string $html, string $group): array
    {
        return ['group' => $group, 'when' => null, 'html' => '<div class="colorfield-row">' . $html . '</div>'];
    }

    /**
     * Соседние поля одной группы — одним блоком с заголовком.
     *
     * Условие показа поднимается на саму группу, когда оно одинаково у всех её
     * полей: иначе при другом варианте блока от группы оставалась бы рамка с
     * заголовком и пустотой внутри — ровно тот вид, который читается как
     * поломка (та же причина, по которой виджет «Меню раздела» не печатает
     * `<aside>` без содержимого).
     *
     * @param list<array{group:string, when:array{field:string, values:list<string|int>}|null, html:string}> $rows
     */
    private static function groupedHtml(array $rows): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $html = '';
        $index = 0;
        $count = count($rows);
        while ($index < $count) {
            $group = $rows[$index]['group'];
            if ($group === '') {
                $html .= $rows[$index]['html'];
                $index++;
                continue;
            }

            $body = '';
            $when = $rows[$index]['when'];
            $sameWhen = true;
            while ($index < $count && $rows[$index]['group'] === $group) {
                $sameWhen = $sameWhen && $rows[$index]['when'] === $when;
                $body .= $rows[$index]['html'];
                $index++;
            }

            $attr = '';
            if ($sameWhen && $when !== null) {
                $attr = ' data-field-when="' . $esc($when['field'])
                    . '" data-field-value="' . $esc(implode(',', $when['values'])) . '"';
                // Условие уехало на группу — снимаем его с самих полей, иначе
                // скрытие считалось бы дважды и осталось бы у поля навсегда,
                // если группа однажды перестанет его нести.
                $body = str_replace(
                    ' data-field-when="' . $esc($when['field']) . '" data-field-value="' . $esc(implode(',', $when['values'])) . '"',
                    '',
                    $body
                );
            }

            $html .= '<fieldset class="bf-group"' . $attr . '><legend>' . $esc($group) . '</legend>'
                . '<div class="bf-group__fields">' . $body . '</div></fieldset>';
        }

        return $html;
    }

    /**
     * Ширина поля в сетке формы: длинные подписи вариантов в половине колонки
     * обрезаются, поэтому такой список занимает строку целиком. Порог — не
     * вкусовое число, а мера: в колонке ~430px помещается около сорока знаков.
     */
    private static function fieldSpan(Field $field): string
    {
        if (in_array($field->kind, ['textarea', 'richtext', 'media', 'media_position', 'icon'], true)) {
            return ' bf-field--full';
        }
        foreach ($field->options as $option) {
            if (mb_strlen($option) > 38) {
                return ' bf-field--full';
            }
        }

        return '';
    }

    /** @param array<string, mixed> $data */
    private static function fieldHtml(string $key, Field $field, array $data): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $name = $field->inputName($key);
        $id = 'bf_' . (string) preg_replace('/[^a-z0-9_]/', '', strtolower($key));
        $when = $field->when === null
            ? ''
            : ' data-field-when="' . $esc($field->when['field']) . '" data-field-value="' . $esc(implode(',', $field->when['values'])) . '"';
        $hint = $field->hint !== '' ? '<span class="form-hint">' . $esc($field->hint) . '</span>' : '';
        $label = '<label for="' . $id . '">' . $esc($field->label) . '</label>';
        $span = self::fieldSpan($field);

        // Готовые виджеты админки приносят собственный `.form-field`, поэтому
        // условие показа вешается обёрткой снаружи, а не атрибутом внутри.
        if (in_array($field->kind, ['media', 'icon', 'color', 'media_position'], true)) {
            $widget = match ($field->kind) {
                'media' => AdminUi::imageField($name, is_scalar($value = $data[$key] ?? '') ? (string) $value : '', ['label' => $field->label, 'hint' => $field->hint]),
                'icon' => AdminUi::iconField($name, $data[$key] ?? '', array_filter([
                    'label' => $field->label,
                    'hint' => $field->hint !== '' ? $field->hint : null,
                ], static fn ($v) => $v !== null)),
                'media_position' => AdminUi::mediaPositionFields(
                    MediaPosition::normalize($data[$key] ?? null),
                    MediaPosition::normalize($data[$key . '_mobile'] ?? null)
                ),
                default => $field->placeholder !== ''
                    ? AdminUi::colorField($name, (string) ($data[$key] ?? ''), $field->label, $field->swatch, $field->placeholder)
                    : AdminUi::colorField($name, (string) ($data[$key] ?? ''), $field->label, $field->swatch),
            };

            // Поле цвета раскладывает своя строка (`.colorfield-row`), и
            // лишняя обёртка вокруг него разорвала бы её ряд.
            if ($field->kind === 'color') {
                return $when === '' ? $widget : '<div' . $when . '>' . $widget . '</div>';
            }

            // Готовый виджет уже несёт свой `.form-field`, поэтому ширину
            // задаёт обёртка: класс на чужом элементе разъехался бы с ним.
            return '<div class="bf-field' . $span . '"' . $when . '>' . $widget . '</div>';
        }

        if ($field->kind === 'bool') {
            // У флажка подпись идёт после самого флажка — так свёрстаны
            // остальные флажки формы блока.
            $checked = array_key_exists($key, $data) ? !empty($data[$key]) : (bool) $field->default;

            return '<div class="form-field form-field--checkbox' . $span . '"' . $when . '>'
                . '<input type="checkbox" id="' . $id . '" name="' . $esc($name) . '" value="1"' . ($checked ? ' checked' : '') . '>'
                . '<label for="' . $id . '">' . $esc($field->label) . '</label>' . $hint . '</div>';
        }

        $value = $data[$key] ?? $field->default;

        // Вариант отображения — плитками с рисунком раскладки, а не списком:
        // список отвечает на вопрос «как это будет выглядеть» словом, и чтобы
        // отличить «Мозаику» от «Колонок», редактор сохранял блок и открывал
        // страницу. Виджет приносит свой контейнер, поэтому условие показа
        // вешается обёрткой снаружи — как у медиаполя и пикера иконок.
        if ($field->kind === 'enum' && $field->variants !== []) {
            $widget = AdminUi::variantField(
                $name,
                is_scalar($value) ? (string) $value : '',
                array_map('strval', $field->options),
                $field->variants,
                $field->label,
                $field->hint,
                $id
            );

            return '<div class="bf-field bf-field--full"' . $when . '>' . $widget . '</div>';
        }

        $control = match ($field->kind) {
            'enum' => self::selectHtml($id, $name, $field->options, is_scalar($value) ? (string) $value : ''),
            'int' => '<input type="number" id="' . $id . '" name="' . $esc($name) . '" min="' . (int) $field->min
                . ($field->max !== null ? '" max="' . $field->max : '') . '" value="' . (int) $value . '">',
            'int_choice' => self::selectHtml($id, $name, $field->options, (string) (int) $value),
            'textarea' => '<textarea id="' . $id . '" name="' . $esc($name) . '" rows="2"'
                . ($field->placeholder !== '' ? ' placeholder="' . $esc($field->placeholder) . '"' : '') . '>'
                . $esc(is_scalar($value) ? (string) $value : '') . '</textarea>',
            'richtext' => '<textarea id="' . $id . '" name="' . $esc($name) . '" rows="3" data-wysiwyg>'
                . $esc(is_scalar($value) ? (string) $value : '') . '</textarea>',
            default => '<input type="text" id="' . $id . '" name="' . $esc($name) . '" value="'
                . $esc(is_scalar($value) ? (string) $value : '') . '"'
                . ($field->placeholder !== '' ? ' placeholder="' . $esc($field->placeholder) . '"' : '') . '>',
        };

        return '<div class="form-field' . $span . '"' . $when . '>' . $label . $control . $hint . '</div>';
    }

    /**
     * Ключи списка — строки (значения enum) или числа (набор чисел): PHP
     * приводит числовую строку в ключе массива к int, и array-key здесь честнее.
     *
     * @param array<array-key, string> $options
     */
    private static function selectHtml(string $id, string $name, array $options, string $current): string
    {
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);
        $html = '<select id="' . $id . '" name="' . $esc($name) . '">';
        foreach ($options as $value => $label) {
            $value = (string) $value;
            $html .= '<option value="' . $esc($value) . '"' . ($current === $value ? ' selected' : '') . '>'
                . $esc($label) . '</option>';
        }

        return $html . '</select>';
    }
}
