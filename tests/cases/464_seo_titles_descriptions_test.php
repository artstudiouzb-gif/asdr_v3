<?php

declare(strict_types=1);

use App\Core\PageHero;
use App\Core\SeoHelper;

test('SEO: название сайта в <title> короткое, не повторяется и не дописывается к длинному заголовку', function (): void {
    $full = 'Агентство стратегического развития и реформ при Президенте Республики Узбекистан';
    assert_same('Документы — АСР', SeoHelper::pageTitle('Документы', $full, 'АСР'));
    assert_same('Документы — ' . $full, SeoHelper::pageTitle('Документы', $full), 'без короткого — полное');
    assert_same($full, SeoHelper::pageTitle('', $full, 'АСР'));
    assert_same($full . ' — Официальный сайт', SeoHelper::pageTitle($full . ' — Официальный сайт', $full, 'АСР'));

    // Одно название в старой и новой латинице — не повод печатать его дважды.
    assert_same('Strategik rivojlanish agentligi', SeoHelper::pageTitle('Strategik rivojlanish agentligi', 'Strategik rivojlaniş agentligi'));

    $long = str_repeat('Заголовок ', 7) . 'новости';
    assert_same($long, SeoHelper::pageTitle($long, $full, 'АСР'));
});

test('SEO: описание берётся из поля, а без него — из текста записи', function (): void {
    $body = '<h2>Заголовок</h2><p>Коротко.</p><p>Первый содержательный абзац новости, которого хватает на описание.</p>';
    assert_same('Анонс из поля', SeoHelper::describe(['', '<p>Анонс<br>из&nbsp;поля</p>'], $body));
    assert_contains('Первый содержательный абзац', SeoHelper::describe(['', null], $body));
    assert_same('', SeoHelper::describe([''], ''));

    // Перенесённые новости набраны в <div> или переносами строк, без абзацев.
    $imported = '<h2>Подзаголовок, который длиннее сорока знаков и всё же не описание</h2><div>12.05</div>'
        . '<div>Агентство провело встречу с экспертами <b>по вопросам</b> стратегического планирования.</div>';
    $expected = 'Агентство провело встречу с экспертами по вопросам стратегического планирования.';
    assert_same($expected, SeoHelper::describe([''], $imported));
    assert_same($expected, SeoHelper::describe([''], "Коротко<br>\r\n" . strtr($expected, [' по ' => "\n по "])));
});

test('SEO: на странице один h1, лишние становятся h2', function (): void {
    $html = '<h1 class="a">Раз</h1><p>…</p><h1 class="b">Два</h1>';
    assert_same('<h1 class="a">Раз</h1><p>…</p><h2 class="b">Два</h2>', PageHero::singleHeading($html, false));
    assert_same('<h2 class="a">Раз</h2><p>…</p><h2 class="b">Два</h2>', PageHero::singleHeading($html, true));
});
