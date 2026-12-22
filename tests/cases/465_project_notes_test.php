<?php

declare(strict_types=1);

test('CLAUDE.md остаётся картой: размер ограничен, каждое решение из docs/notes названо', function (): void {
    // Файл читается целиком в каждом сеансе. Прежде подробности дописывались
    // прямо в него, и он вырос до трёхсот тысяч знаков: карта занимала больше
    // места, чем оставалось на работу.
    $map = (string) file_get_contents(APP_ROOT . '/CLAUDE.md');
    assert_true(mb_strlen($map) <= 32000, 'CLAUDE.md вырос до ' . mb_strlen($map) . ' знаков: подробности — в docs/notes');

    $flat = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));
    $map = $flat($map);
    $files = glob(APP_ROOT . '/docs/notes/*.md') ?: [];
    assert_true($files !== [], 'файлы областей на месте');

    $missing = [];
    foreach ($files as $file) {
        $name = 'docs/notes/' . basename($file);
        assert_contains('`' . $name . '`', $map, $name . ' назван в карте');
        preg_match_all('/^- \*\*(.+?)\*\*/msu', (string) file_get_contents($file), $found);
        foreach ($found[1] as $title) {
            $title = rtrim($flat($title), '.:');
            if (!str_contains($map, '- ' . $title)) {
                $missing[] = $name . ': ' . $title;
            }
        }
    }
    assert_same([], $missing, 'решение записано, а в карте его нет — его никто не найдёт');
});
