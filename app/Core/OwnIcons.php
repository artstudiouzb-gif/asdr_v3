<?php

declare(strict_types=1);

namespace App\Core;

use App\Models\Setting;

/**
 * Иконки содержимого — своим набором вместо стандартного.
 *
 * Иконку в блоке редактор когда-то выбрал из Tabler, и таких мест сотни на
 * трёх языках. Подмена идёт на выводе: в базе остаётся прежнее имя, поэтому
 * настройка «Дизайна» возвращает стандартные иконки одним переключением.
 *
 * Служебные иконки (стрелки, поиск, соцсети) сюда не входят: их шаблоны
 * зовут Icon::render().
 */
final class OwnIcons
{
    /** С этого размера видны детали — берётся подробный рисунок, мельче простой. */
    public const DETAILED_FROM = 56;

    /** Русские подписи набора: имя без приставки agency-[mini-]. */
    public const LABELS = [
        'document' => 'Документ', 'monitoring' => 'Мониторинг', 'industry' => 'Отрасль',
        'region' => 'Регион', 'talent' => 'Кадры', 'partners' => 'Партнёры',
        'coordination' => 'Координация', 'method' => 'Методика', 'research' => 'Исследование',
        'idea' => 'Идея', 'global' => 'Мир', 'data' => 'Данные', 'solution' => 'Решение',
        'geoportal' => 'Геопортал', 'dialogue' => 'Диалог', 'time' => 'Время',
        'finance' => 'Финансы', 'mail' => 'Почта', 'phone' => 'Телефон',
        'location' => 'Адрес', 'government' => 'Ведомство', 'justice' => 'Правосудие',
        'digital' => 'Цифровизация', 'award' => 'Кубок', 'medal' => 'Медаль',
        'certificate' => 'Сертификат', 'book' => 'Книга', 'process' => 'Процесс',
        'security' => 'Безопасность', 'target' => 'Цель', 'openness' => 'Открытость',
        'done' => 'Готово', 'network' => 'Взаимодействие', 'analytics' => 'Аналитика',
        'share' => 'Доля', 'citizen' => 'Гражданин', 'business' => 'Бизнес',
        'automation' => 'Автоматизация', 'audio' => 'Аудио', 'dashboard' => 'Панель',
        'cancel' => 'Отмена', 'exchange' => 'Обмен', 'building' => 'Здание',
    ];

    /** Свой рисунок => имена Tabler с тем же смыслом. */
    private const SAME_MEANING = [
        'document' => ['file-text', 'file-description', 'file', 'files', 'notes', 'report', 'clipboard-text'],
        'monitoring' => ['report-analytics', 'gauge', 'activity', 'activity-heartbeat', 'heartbeat'],
        'industry' => ['building-factory', 'building-factory-2', 'pick'],
        'region' => ['map', 'map-2', 'map-pins'],
        'talent' => ['school'],
        'partners' => ['users', 'users-group', 'friends', 'heart-handshake'],
        'coordination' => ['hierarchy', 'hierarchy-2', 'hierarchy-3', 'sitemap'],
        'method' => ['file-pencil', 'clipboard-list', 'clipboard-check', 'checklist', 'list-check'],
        'research' => ['world-search', 'map-search', 'zoom-check', 'scan-eye', 'search', 'file-search'],
        'idea' => ['bulb'],
        'global' => ['world', 'world-www', 'globe'],
        'data' => ['database'],
        'solution' => ['flag', 'flag-2', 'flag-3'],
        'geoportal' => ['stack', 'stack-2', 'stack-3'],
        'dialogue' => ['message', 'messages', 'message-circle', 'message-2'],
        'time' => ['clock', 'clock-hour-4', 'stopwatch', 'hourglass', 'hourglass-low', 'hourglass-high'],
        'finance' => ['coin', 'coins', 'cash', 'wallet', 'receipt', 'report-money'],
        'mail' => ['mail'],
        'phone' => ['phone', 'phone-call'],
        'location' => ['map-pin'],
        'government' => ['building-bank'],
        'justice' => ['scale', 'gavel'],
        'digital' => ['device-desktop', 'device-laptop'],
        'award' => ['trophy'],
        'medal' => ['medal', 'medal-2', 'award'],
        'certificate' => ['certificate', 'certificate-2', 'file-certificate'],
        'book' => ['book', 'book-2', 'books'],
        'process' => ['route', 'route-2'],
        'security' => ['shield', 'shield-check', 'shield-lock', 'lock'],
        'target' => ['target', 'target-arrow'],
        'openness' => ['eye'],
        'done' => ['check', 'checks', 'circle-check'],
        'network' => ['affiliate', 'network', 'chart-dots', 'chart-dots-2', 'chart-dots-3'],
        'analytics' => ['chart-bar', 'chart-line', 'chart-area', 'trending-up'],
        'share' => ['chart-donut', 'chart-pie', 'chart-pie-2'],
        'citizen' => ['user', 'user-check', 'user-plus', 'user-star'],
        'business' => ['briefcase'],
        'automation' => ['settings', 'settings-automation', 'tools', 'tool'],
        'audio' => ['headphones'],
        'dashboard' => ['layout-dashboard'],
        'cancel' => ['file-off', 'file-x'],
        'exchange' => ['arrows-exchange', 'arrows-shuffle', 'repeat', 'refresh'],
        'building' => ['building', 'building-community', 'buildings'],
    ];

    /** @var array<string,string>|null имя Tabler => свой рисунок */
    private static ?array $byTabler = null;

    /** Иконка содержимого в размере, с которым её увидит посетитель. */
    public static function render(
        mixed $name,
        int $size,
        string $class = 'ui-icon',
        float $strokeWidth = 2.0
    ): string {
        return Icon::render(self::nameFor($name, $size), $size, $class, $strokeWidth);
    }

    /** Имя рисунка: свой, если он есть для этого смысла, иначе прежний. */
    public static function nameFor(mixed $name, int $size): string
    {
        $resolved = Icon::resolvedName($name);
        if ($resolved === '') {
            return '';
        }
        // Свою иконку выбрали явно: подробный рисунок в мелком размере
        // сливается, поэтому под плитку берётся простой вариант.
        $own = str_starts_with($resolved, 'agency-');
        if (!$own && Setting::get('design_own_icons', 'on') === 'off') {
            return $resolved;
        }
        $key = $own
            ? (string) preg_replace('/^agency-(?:mini-)?/', '', $resolved)
            : (self::byTabler()[$resolved] ?? '');
        if ($key === '') {
            return $resolved;
        }
        $detailed = 'agency-' . $key;
        $simple = 'agency-mini-' . $key;
        if ($size >= self::DETAILED_FROM && $resolved !== $simple && Icon::isAvailable($detailed)) {
            return $detailed;
        }

        return Icon::isAvailable($simple) ? $simple : $resolved;
    }

    /**
     * Набор с подписями для окна выбора: имя иконки => подпись.
     *
     * @return array<string,string>
     */
    public static function labels(): array
    {
        $labels = [];
        foreach (self::LABELS as $key => $label) {
            $detailed = Icon::isAvailable('agency-' . $key);
            if ($detailed) {
                $labels['agency-' . $key] = $label;
            }
            if (Icon::isAvailable('agency-mini-' . $key)) {
                $labels['agency-mini-' . $key] = $label . ($detailed ? ' (простая)' : '');
            }
        }

        return $labels;
    }

    /** @return array<string,string> */
    private static function byTabler(): array
    {
        if (self::$byTabler === null) {
            self::$byTabler = [];
            foreach (self::SAME_MEANING as $key => $names) {
                foreach ($names as $name) {
                    self::$byTabler[$name] = $key;
                }
            }
        }

        return self::$byTabler;
    }
}
