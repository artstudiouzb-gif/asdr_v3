<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\ImageField;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;
use App\Models\Language;
use App\Models\MenuItem;
use App\Models\Page;

final class MenuController
{
    public function index(): void
    {
        Auth::requireSuperAdmin();
        View::render('admin/menu/index', [
            'tree' => MenuItem::allTree(),
            'items' => MenuItem::all(),
            // Проекты — такие же записи pages, и в меню их ставят так же часто,
            // как обычные страницы: показываем оба списка одним выбором.
            'pages' => Page::filter('published'),
            'projects' => Page::filter('published', null, 'project'),
            'languages' => Language::active(),
        ]);
    }

    public function store(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        [$data, $error] = $this->collectInput();
        if ($error !== null) {
            Flash::error($error);
            $this->redirectToMenu(Input::post()->raw('lang'));
        }

        $parentError = MenuItem::validateParent($data['parent_id'], null, $data['lang']);
        if ($parentError !== null) {
            Flash::error($parentError);
            $this->redirectToMenu((string) $data['lang']);
        }

        $id = MenuItem::create($data);
        Flash::success('Пункт меню добавлен.');
        $this->redirectToMenu((string) $data['lang'], $id);
    }

    /** @param array<string, string> $params */
    public function update(array $params): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $item = MenuItem::findById((int) $params['id']);
        if (!$item) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        [$data, $error] = $this->collectInput($item);
        if ($error !== null) {
            Flash::error($error);
            $this->redirectToMenu((string) $item['lang'], (int) $item['id']);
        }

        $parentError = MenuItem::validateParent($data['parent_id'], (int) $item['id'], $data['lang']);
        if ($parentError !== null) {
            Flash::error($parentError);
            $this->redirectToMenu((string) $data['lang'], (int) $item['id']);
        }

        MenuItem::update((int) $item['id'], $data);
        Flash::success('Пункт меню обновлён.');
        $this->redirectToMenu((string) $data['lang'], (int) $item['id']);
    }

    /**
     * AJAX: пакетное сохранение порядка и вложенности (drag-and-drop, задача 3).
     */
    public function reorder(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();
        header('Content-Type: application/json');

        $ids = Input::post()->all()['id'] ?? [];
        $parents = Input::post()->all()['parent_id'] ?? [];
        if (!is_array($ids)) {
            echo json_encode(['ok' => false, 'error' => 'bad_request']);
            return;
        }

        $rows = [];
        foreach (array_values($ids) as $i => $id) {
            $parent = $parents[$i] ?? '';
            $rows[] = [
                'id' => (int) $id,
                'parent_id' => ($parent === '' || $parent === '0') ? null : (int) $parent,
                'sort_order' => $i + 1,
            ];
        }

        try {
            MenuItem::reorder($rows);
            echo json_encode(['ok' => true]);
        } catch (\DomainException $e) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('Не удалось сохранить порядок меню', ['error' => $e->getMessage()]);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'server_error']);
        }
    }

    public function synchronize(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $sourceLang = Input::post()->str('source_lang');
        $targetLang = Input::post()->str('target_lang');
        try {
            $result = MenuItem::synchronizeLanguage($sourceLang, $targetLang);
            $message = sprintf(
                'Меню синхронизировано: создано %d, заменено %d.',
                $result['created'],
                $result['replaced']
            );
            if ($result['skipped'] > 0) {
                $message .= sprintf(
                    ' Пропущено %d пунктов без опубликованной страницы целевого языка.',
                    $result['skipped']
                );
            }
            Flash::success($message);
        } catch (\DomainException $e) {
            Flash::error($e->getMessage());
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('Не удалось синхронизировать меню', ['error' => $e->getMessage()]);
            Flash::error('Не удалось синхронизировать меню. Проверьте структуру и повторите попытку.');
        }

        $this->redirectToMenu($targetLang);
    }

    /** @param array<string, string> $params */
    public function destroy(array $params): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        $item = MenuItem::findById($id);
        MenuItem::delete($id);
        Flash::success('Пункт меню удалён.');
        $this->redirectToMenu((string) ($item['lang'] ?? ''));
    }

    /** @param array<string, string> $params */
    public function move(array $params): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        $item = MenuItem::findById($id);
        $direction = Input::post()->raw('direction') === 'up' ? 'up' : 'down';
        MenuItem::move($id, $direction);
        $this->redirectToMenu((string) ($item['lang'] ?? ''), $id);
    }

    /**
     * @param array<string, mixed>|null $existing
     * @return array{0: array, 1: string|null}
     */
    private function collectInput(?array $existing = null): array
    {
        $title = Input::post()->str('title');
        // Меню теперь всегда привязано к конкретному языку (без «Все языки»):
        // пустой/неактивный — на язык по умолчанию.
        $lang = Input::post()->raw('lang');
        if ($lang === '' || !Language::isActive($lang)) {
            $lang = Language::defaultCode();
        }
        $isDivider = Input::post()->bool('is_divider');
        $iconSvg = Input::post()->raw('icon_svg');
        $urlType = Input::post()->oneOf('url_type', ['page', 'news_index', 'custom'], 'custom');
        $urlValue = match ($urlType) {
            'page' => Input::post()->str('page_slug', Input::post()->str('url_value')),
            'custom' => Input::post()->str('custom_url', Input::post()->str('url_value')),
            default => '',
        };

        // Разделитель — визуальный элемент без ссылки и, как правило, без названия.
        if ($isDivider) {
            return [[
                'title' => $title !== '' ? $title : '—',
                'lang' => $lang,
                'icon_svg' => null,
                'icon_image' => null,
                'icon_image_light' => null,
                'icon_size' => 0,
                'is_divider' => true,
                'url_type' => 'custom',
                'url_value' => null,
                'parent_id' => null,
                'is_active' => Input::post()->bool('is_active'),
            ], null];
        }

        if ($title === '') {
            return [[], 'Укажите название пункта меню.'];
        }
        if ($urlType === 'page' && $urlValue === '') {
            return [[], 'Выберите страницу для пункта меню.'];
        }
        if ($urlType === 'page') {
            $page = Page::findPublishedMenuTarget($urlValue, $lang);
            if ($page === null) {
                return [[], 'Для выбранного языка нет опубликованной версии этой страницы.'];
            }
            $urlValue = Page::menuTargetValue($page);
        }
        if ($urlType === 'custom' && $urlValue === '') {
            return [[], 'Укажите URL для пункта меню.'];
        }
        if ($urlType === 'custom' && !\App\Core\UrlGuard::isSafeLink($urlValue)) {
            return [[], 'Недопустимый URL: разрешены http(s)-ссылки, относительные пути, mailto/tel.'];
        }
        if ($urlType === 'news_index') {
            $urlValue = '';
        }

        // Своя картинка главнее иконки из каталога: загруженный SVG/PNG —
        // это знак, которого в Tabler нет (герб, логотип программы).
        try {
            $iconImage = ImageField::resolve('icon_image_file', 'icon_image', $existing['icon_image'] ?? null, Auth::id());
            $iconImageLight = ImageField::resolve('icon_image_light_file', 'icon_image_light', $existing['icon_image_light'] ?? null, Auth::id());
        } catch (\Throwable $e) {
            return [[], 'Не удалось загрузить иконку: ' . $e->getMessage()];
        }
        foreach ([$iconImage, $iconImageLight] as $candidate) {
            if ($candidate !== null && $candidate !== '' && MenuItem::cleanIconImage($candidate) === null) {
                return [[], 'Иконка должна быть картинкой SVG, PNG, WebP, JPG или GIF из медиатеки.'];
            }
        }

        $parentRaw = Input::post()->str('parent_id');
        $parentId = ($parentRaw === '' || $parentRaw === '0') ? null : (int) $parentRaw;
        $badgeText = Input::post()->str('badge_text');
        $badgeColor = Input::post()->str('badge_color', 'red');
        $badgePos = Input::post()->str('badge_pos', 'right');

        return [[
            'title' => $title,
            'lang' => $lang,
            'icon_svg' => $iconSvg,
            'icon_image' => $iconImage,
            'icon_image_light' => $iconImageLight,
            'icon_size' => MenuItem::cleanIconSize(Input::post()->int('icon_size')),
            'hide_title' => Input::post()->bool('hide_title'),
            'badge_text' => $badgeText !== '' ? $badgeText : null,
            'badge_color' => $badgeColor,
            'badge_pos' => $badgePos,
            'is_divider' => false,
            'url_type' => $urlType,
            'url_value' => $urlValue !== '' ? $urlValue : null,
            'new_tab' => Input::post()->bool('new_tab'),
            'parent_id' => $parentId,
            // Раскладка подменю: 0 — обычная выпадашка, 2..4 — мега-меню.
            'mega_columns' => \App\Models\MenuItem::megaColumns(Input::post()->raw('mega_columns', '0'), $parentId),
            'is_active' => Input::post()->bool('is_active'),
        ], null];
    }

    private function redirectToMenu(string $lang = '', ?int $selectedId = null): never
    {
        $lang = Language::isActive($lang) ? $lang : Language::defaultCode();
        $query = ['lang' => $lang];
        if ($selectedId !== null && $selectedId > 0) {
            $query['selected'] = $selectedId;
        }
        Redirect::to('/admin/menu?' . http_build_query($query));
    }
}
