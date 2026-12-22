<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Cache;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Lang;
use App\Core\Redirect;
use App\Core\UzCyrillic;
use App\Core\View;
use App\Models\InterfaceTranslation;
use App\Models\Language;
use App\Models\Setting;

final class LanguageController
{
    public function index(): void
    {
        Auth::requireSuperAdmin();
        View::render('admin/languages/index', ['items' => Language::all()]);
    }

    public function translations(): void
    {
        Auth::requireSuperAdmin();

        $languages = array_values(array_filter(
            Language::all(),
            static fn (array $item): bool => (string) ($item['code'] ?? '') !== 'ru'
        ));
        $requested = strtolower(Input::query()->str('lang'));
        $codes = array_map(static fn (array $item): string => (string) $item['code'], $languages);
        $lang = in_array($requested, $codes, true) ? $requested : ($codes[0] ?? 'uz');

        $query = Input::query()->str('q');
        $status = Input::query()->raw('status', 'all');
        if (!in_array($status, ['all', 'missing', 'custom'], true)) {
            $status = 'all';
        }

        $base = Lang::baseTable($lang);
        $custom = InterfaceTranslation::forLanguage($lang);
        $sourceKeys = Lang::sourceKeys();
        $rows = [];
        $translated = 0;
        $customCount = 0;

        foreach ($sourceKeys as $key) {
            $baseValue = (string) ($base[$key] ?? '');
            $customValue = (string) ($custom[$key] ?? '');
            $effective = $customValue !== '' ? $customValue : $baseValue;
            if ($effective !== '') {
                $translated++;
            }
            if ($customValue !== '') {
                $customCount++;
            }
            if ($query !== ''
                && mb_stripos($key, $query) === false
                && mb_stripos($effective, $query) === false) {
                continue;
            }
            if ($status === 'missing' && $effective !== '') {
                continue;
            }
            if ($status === 'custom' && $customValue === '') {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'base' => $baseValue,
                'custom' => $customValue,
                'effective' => $effective,
                'missing' => $effective === '',
            ];
        }

        $perPage = 100;
        $page = Input::query()->int('page', 1, 1);
        $totalFiltered = count($rows);
        $pages = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $pages);
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        View::render('admin/languages/translations', [
            'languages' => $languages,
            'lang' => $lang,
            'rows' => $rows,
            'query' => $query,
            'status' => $status,
            'page' => $page,
            'pages' => $pages,
            'totalFiltered' => $totalFiltered,
            'total' => count($sourceKeys),
            'translated' => $translated,
            'customCount' => $customCount,
        ]);
    }

    public function saveTranslations(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $lang = strtolower(Input::post()->str('lang'));
        $allowed = array_map(
            static fn (array $item): string => (string) $item['code'],
            array_filter(Language::all(), static fn (array $item): bool => (string) ($item['code'] ?? '') !== 'ru')
        );
        if (!in_array($lang, $allowed, true)) {
            Flash::error('Выберите существующий язык перевода.');
            Redirect::to('/admin/languages/translations');
        }

        $keys = Input::post()->array('translation_key');
        $values = Input::post()->array('translation_value');
        $known = array_fill_keys(Lang::sourceKeys(), true);
        $save = [];
        foreach ($keys as $index => $key) {
            $key = (string) $key;
            if (!isset($known[$key])) {
                continue;
            }
            $save[$key] = $values[$index] ?? '';
        }

        InterfaceTranslation::saveLanguage($lang, $save);
        Lang::flush();
        Flash::success('Переводы интерфейса сохранены.');

        $query = Input::post()->str('q');
        $status = Input::post()->raw('status', 'all');
        $page = Input::post()->int('page', 1, 1);
        $params = http_build_query(array_filter([
            'lang' => $lang,
            'q' => $query,
            'status' => $status !== 'all' ? $status : '',
            'page' => $page > 1 ? $page : '',
        ], static fn ($value): bool => $value !== ''));

        Redirect::to('/admin/languages/translations' . ($params !== '' ? '?' . $params : ''));
    }

    /** Узбекская кириллица в переключателе языков: показывать или нет. */
    public function script(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $enabled = Input::post()->bool('uz_cyrillic');
        Setting::set(UzCyrillic::SETTING, $enabled ? '1' : '0');
        Setting::set(\App\Core\UzLatin::SETTING, Input::post()->bool('uz_latin_new') ? '1' : '0');
        // Пункт «Ўзбекча» печатает шапка, а она лежит в кэше страниц.
        Cache::forgetPrefix('page:');
        Flash::success('Письменности сохранены. ' . ($enabled ? 'Кириллица включена.' : 'Кириллица выключена: пункт «Ўзбекча» убран из переключателя языков.'));

        Redirect::to('/admin/languages');
    }

    /**
     * Узбекские записи базы — новой латиницей. Разово и по кнопке: операция
     * ложится в журнал «Найти и заменить», оттуда её и отменяют.
     */
    public function convertLatin(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $result = \App\Core\TextReplace::convertLanguage(
            'uz',
            static fn (string $text): string => \App\Core\UzLatin::html($text),
            'Новая латиница (узбекские записи)',
            Auth::id()
        );
        Flash::success($result['fields'] === 0
            ? 'Узбекские записи уже записаны новой латиницей — менять нечего.'
            : 'Переведено полей: ' . $result['fields'] . '. Отменить можно в «Инструменты» → «Найти и заменить» → «Последние замены».');

        Redirect::to('/admin/languages');
    }

    public function store(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        [$data, $error] = $this->collectInput(null);
        if ($error !== null) {
            Flash::error($error);
            Redirect::to('/admin/languages');
        }

        Language::create($data);
        Flash::success('Язык добавлен.');
        Redirect::to('/admin/languages');
    }

    /** @param array<string, string> $params */
    public function update(array $params): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        $lang = Language::findById($id);
        if (!$lang) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        [$data, $error] = $this->collectInput($id);
        if ($error !== null) {
            Flash::error($error);
            Redirect::to('/admin/languages');
        }

        $oldCode = (string) ($lang['code'] ?? '');
        Language::update($id, $data);
        InterfaceTranslation::renameLanguage($oldCode, (string) $data['code']);
        Lang::flush();
        Flash::success('Язык обновлён.');
        Redirect::to('/admin/languages');
    }

    /** @param array<string, string> $params */
    public function destroy(array $params): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        $lang = Language::findById($id);
        if ($lang && (int) $lang['is_default'] === 1) {
            Flash::error('Нельзя удалить язык по умолчанию. Сначала назначьте другой язык основным.');
            Redirect::to('/admin/languages');
        }

        if ($lang) {
            InterfaceTranslation::deleteLanguage((string) ($lang['code'] ?? ''));
        }
        Language::delete($id);
        Lang::flush();
        Flash::success('Язык удалён.');
        Redirect::to('/admin/languages');
    }

    /**
     * @return array{0: array, 1: string|null}
     */
    private function collectInput(?int $id): array
    {
        $code = strtolower(Input::post()->str('code'));
        $name = Input::post()->str('name');

        if (!preg_match('/^[a-z]{2,8}$/', $code)) {
            return [[], 'Код языка должен состоять из 2–8 латинских букв (например, ru, uz, en).'];
        }
        if ($name === '') {
            return [[], 'Укажите название языка.'];
        }
        if (Language::codeExists($code, $id)) {
            return [[], 'Язык с таким кодом уже существует.'];
        }

        return [[
            'code' => $code,
            'name' => $name,
            'short_name' => Input::post()->str('short_name'),
            'is_default' => Input::post()->bool('is_default'),
            'is_active' => Input::post()->bool('is_active'),
            'is_public' => Input::post()->bool('is_public'),
            'sort_order' => Input::post()->int('sort_order'),
        ], null];
    }
}
