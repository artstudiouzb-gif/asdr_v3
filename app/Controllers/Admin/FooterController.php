<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FooterConfig;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;

final class FooterController
{
    public function index(): void
    {
        Auth::requireSuperAdmin();
        View::render('admin/footer/index', [
            'config' => FooterConfig::get(),
            'languages' => \App\Models\Language::active(),
            'defaultLangCode' => strtolower(\App\Models\Language::defaultCode()),
        ]);
    }

    public function update(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $columns = [];
        foreach (Input::post()->array('columns') as $col) {
            $columns[] = [
                'heading' => (string) ($col['heading'] ?? ''),
                'widget' => (string) ($col['widget'] ?? ''),
                'text' => (string) ($col['text'] ?? ''),
                'widget2' => (string) ($col['widget2'] ?? ''),
                'text2' => (string) ($col['text2'] ?? ''),
                'heading_by_lang' => (array) ($col['heading_by_lang'] ?? []),
                'text_by_lang' => (array) ($col['text_by_lang'] ?? []),
                'text2_by_lang' => (array) ($col['text2_by_lang'] ?? []),
            ];
        }

        $bottomLinks = [];
        foreach (Input::post()->array('bottom_links') as $link) {
            if (!is_array($link)) {
                continue;
            }
            $bottomLinks[] = [
                'label' => (string) ($link['label'] ?? ''),
                'url' => (string) ($link['url'] ?? ''),
            ];
        }

        FooterConfig::save([
            // Версия формата приходит из формы: разовый перенос колонок не
            // должен повторяться при каждом сохранении (иначе удалённые
            // «Контакты» возвращались бы сами).
            'v' => Input::post()->int('v', 1),
            'style' => Input::post()->raw('style', 'columns'),
            'columns' => $columns,
            'bottom' => \App\Core\Input::post()->str('bottom'),
            'bottom_by_lang' => Input::post()->array('bottom_by_lang'),
            'bottom_text' => Input::post()->str('bottom_text'),
            'bottom_text_by_lang' => Input::post()->array('bottom_text_by_lang'),
            'bottom_links' => $bottomLinks,
            // Фон подвала описывают те же поля, что и фон секции страницы,
            // поэтому и разбирает их тот же нормализатор.
            'background' => \App\Core\BlockData\BlockPresentationNormalizer::background(Input::post()->all()),
        ]);

        Flash::success('Подвал сохранён.');
        Redirect::to('/admin/footer');
    }
}
