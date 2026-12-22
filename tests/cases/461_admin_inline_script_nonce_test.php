<?php

declare(strict_types=1);

// CSP панели пропускает инлайновый скрипт только с nonce. Без него браузер
// молча не выполняет код: так не работала кнопка «Добавить документ» у новости.
test('Инлайновые скрипты панели несут nonce', function (): void {
    $bad = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/app/Views/admin', FilesystemIterator::SKIP_DOTS)) as $file) {
        $source = (string) file_get_contents((string) $file);
        // В теге бывает вставка PHP: её закрывающая скобка тег не закрывает.
        preg_match_all('~<script\b((?:<\?.*?\?>|[^>])*)>~is', $source, $tags);
        foreach ($tags[1] as $attributes) {
            if (preg_match('~\bsrc\s*=|\bnonce\s*=|type\s*=\s*["\']application/json~i', $attributes) !== 1) {
                $bad[] = str_replace(APP_ROOT . '/', '', (string) $file);
            }
        }
    }
    assert_same([], $bad, 'скрипт без nonce не выполнится');
});
