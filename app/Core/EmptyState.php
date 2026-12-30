<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Пустое состояние публичной части — два вида и больше ни одного.
 *
 * Раздел, в котором пока ничего нет, — целый экран: знак, строка о том, чего
 * нет, и выход туда, где материалы есть. Блок внутри страницы экрана не
 * занимает — ему хватает строки, а если кроме неё в блоке ничего нет, секция
 * на сайт не выводится (BlockRenderer::isVisuallyEmpty).
 *
 * Тексты у каждого места свои, общий только вид.
 */
final class EmptyState
{
    /** Класс строки блока: по нему же рендер узнаёт, что содержимого нет. */
    public const NOTE_CLASS = 'empty-note';

    /** Пустой раздел: знак, текст, необязательное пояснение и ссылка. */
    public static function section(string $text, string $linkLabel, string $linkUrl, string $hint = ''): string
    {
        return '<div class="empty-state">'
            . '<span class="empty-state__mark" aria-hidden="true"></span>'
            . '<p class="empty-state__text">' . self::esc($text) . '</p>'
            . ($hint !== '' ? '<p class="empty-state__hint">' . self::esc($hint) . '</p>' : '')
            . '<a class="btn" href="' . self::esc($linkUrl) . '">' . self::esc($linkLabel) . '</a>'
            . '</div>';
    }

    /** Строка в пустом блоке. */
    public static function note(string $text): string
    {
        return '<p class="' . self::NOTE_CLASS . '">' . self::esc($text) . '</p>';
    }

    /** Убирает строки пустых блоков: сообщение о пустоте — не содержимое. */
    public static function withoutNotes(string $html): string
    {
        return preg_replace('#<p class="' . self::NOTE_CLASS . '"[^>]*>.*?</p>#is', '', $html) ?? $html;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
}
