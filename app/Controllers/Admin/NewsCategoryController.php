<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;
use App\Models\Language;
use App\Models\NewsCategory;
use App\Models\NewsCategoryTranslation;

/**
 * Категории новостей: список, создание, редактирование (включая переводы
 * названия), удаление.
 *
 * Категория — не бейдж: она хранится ссылкой (news.category_id), поэтому
 * переименование правит одно место, а не каждую новость.
 */
final class NewsCategoryController
{
    public function index(): void
    {
        Auth::requireLogin();

        $items = NewsCategory::all();
        View::render('admin/news_categories/index', [
            'items' => $items,
            'counts' => NewsCategory::newsCounts(),
            'langMap' => NewsCategoryTranslation::availableLangsForIds(
                array_map(static fn (array $item): int => (int) $item['id'], $items)
            ),
        ]);
    }

    public function store(): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $id = NewsCategory::create(
            Input::post()->raw('name'),
            Input::post()->raw('slug')
        );
        if ($id === null) {
            Flash::error('Укажите название категории.');
            Redirect::to('/admin/news-categories');
        }

        Flash::success('Категория создана — добавьте переводы названия.');
        Redirect::to('/admin/news-categories/' . $id . '/edit');
    }

    /** @param array<string, string> $params */
    public function edit(array $params): void
    {
        Auth::requireLogin();

        $category = NewsCategory::find((int) $params['id']);
        if ($category === null) {
            http_response_code(404);
            View::render('errors/404');

            return;
        }

        View::render('admin/news_categories/form', [
            'category' => $category,
            'translations' => NewsCategoryTranslation::forCategory((int) $category['id']),
            'newsCount' => NewsCategory::newsCounts()[(int) $category['id']] ?? 0,
        ]);
    }

    /** @param array<string, string> $params */
    public function update(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        if (NewsCategory::find($id) === null) {
            http_response_code(404);
            View::render('errors/404');

            return;
        }

        $name = Input::post()->str('name');
        if ($name === '') {
            Flash::error('Название категории не может быть пустым.');
            Redirect::to('/admin/news-categories/' . $id . '/edit');
        }

        NewsCategory::update(
            $id,
            $name,
            Input::post()->raw('slug'),
            Input::post()->bool('is_active'),
            Input::post()->int('sort_order'),
            Input::post()->raw('icon')
        );
        $this->saveTranslations($id);

        Flash::success('Категория сохранена.');
        Redirect::to('/admin/news-categories/' . $id . '/edit');
    }

    /** @param array<string, string> $params */
    public function destroy(array $params): void
    {
        Auth::requireLogin();
        Csrf::verifyRequest();

        $id = (int) $params['id'];
        NewsCategory::delete($id);

        // Новости не удаляются вместе с категорией: внешний ключ обнуляет
        // category_id, запись остаётся в ленте без рубрики.
        Flash::success('Категория удалена. Новости остались — у них снята категория.');
        Redirect::to('/admin/news-categories');
    }

    /** Переводы названия для всех НЕ-основных активных языков. */
    private function saveTranslations(int $categoryId): void
    {
        $defaultCode = Language::defaultCode();
        $input = Input::post()->array('translations');
        foreach (Language::active() as $language) {
            $code = (string) $language['code'];
            if ($code === $defaultCode) {
                continue;
            }
            NewsCategoryTranslation::upsert($categoryId, $code, (string) ($input[$code]['name'] ?? ''));
        }
    }
}
