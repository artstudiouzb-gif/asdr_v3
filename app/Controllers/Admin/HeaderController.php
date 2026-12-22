<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HeaderConfig;
use App\Core\ImageField;
use App\Core\Input;
use App\Core\Redirect;
use App\Core\View;

final class HeaderController
{
    public function index(): void
    {
        Auth::requireSuperAdmin();
        View::render('admin/header/index', ['config' => HeaderConfig::get()]);
    }

    public function update(): void
    {
        Auth::requireSuperAdmin();
        Csrf::verifyRequest();

        $social = [];
        foreach (Input::post()->array('social') as $btn) {
            $social[] = [
                'network' => trim((string) ($btn['network'] ?? '')),
                'url' => trim((string) ($btn['url'] ?? '')),
            ];
        }

        // Конструктор: порядок элементов по зонам (скрытые поля с CSV,
        // заполняемые drag-and-drop в админке) — отдельно для десктопа и мобильного.
        $parseZones = static function (string $key): array {
            $out = [];
            foreach (['left', 'center', 'right'] as $zone) {
                $raw = Input::post()->group($key)->raw($zone);
                $out[$zone] = array_values(array_filter(array_map('trim', explode(',', $raw))));
            }
            return $out;
        };

        // Светлый логотип: URL из поля, загрузка файла или ранее сохранённое.
        $current = HeaderConfig::get();
        $logoLight = ImageField::resolve(
            'logo_light_file',
            'logo_light',
            (string) ($current['logo_light'] ?? ''),
            Auth::id()
        );

        // Логотипы для каждого языка (основной + светлый), по активным языкам.
        $logoByLang = [];
        $logoLightByLang = [];
        foreach (\App\Models\Language::active() as $lng) {
            $code = (string) $lng['code'];
            $main = ImageField::resolve(
                'logo_lang_' . $code . '_file',
                'logo_lang_' . $code,
                (string) ($current['logo_by_lang'][$code] ?? ''),
                Auth::id()
            );
            if (trim((string) $main) !== '') {
                $logoByLang[$code] = trim((string) $main);
            }
            $light = ImageField::resolve(
                'logo_light_lang_' . $code . '_file',
                'logo_light_lang_' . $code,
                (string) ($current['logo_light_by_lang'][$code] ?? ''),
                Auth::id()
            );
            if (trim((string) $light) !== '') {
                $logoLightByLang[$code] = trim((string) $light);
            }
        }

        HeaderConfig::save([
            'logo_position' => Input::post()->raw('logo_position', 'left'),
            'logo_width' => Input::post()->raw('logo_width', (string) HeaderConfig::DEFAULTS['logo_width']),
            'logo_height' => Input::post()->raw('logo_height', (string) HeaderConfig::DEFAULTS['logo_height']),
            'menu_position' => Input::post()->raw('menu_position', (string) HeaderConfig::DEFAULTS['menu_position']),
            'sticky' => Input::post()->bool('header_sticky'),
            'sticky_full_width' => Input::post()->bool('header_sticky_full_width'),
            'transparent' => Input::post()->bool('header_transparent'),
            'logo_light' => $logoLight ?? '',
            'logo_by_lang' => $logoByLang,
            'logo_light_by_lang' => $logoLightByLang,
            'elements' => $parseZones('elements'),
            'elements_mobile' => $parseZones('elements_mobile'),
            'language_switcher' => [
                'enabled' => Input::post()->bool('ls_enabled'),
                'format' => Input::post()->raw('ls_format', 'code'),
                'style' => Input::post()->raw('ls_style', 'dropdown'),
                'always_show' => Input::post()->bool('ls_always_show'),
            ],
            'social_buttons' => $social,
            'social_style' => Input::post()->raw('social_style', 'monochrome'),
            'cta' => [
                'enabled' => Input::post()->bool('cta_enabled'),
                'text' => Input::post()->raw('cta_text', ''),
                'url' => Input::post()->raw('cta_url', ''),
                'style' => Input::post()->raw('cta_style', 'filled'),
                'icon' => Input::post()->raw('cta_icon', 'none'),
            ],
            'search' => [
                'style' => Input::post()->raw('search_style', 'inline'),
                'placeholder' => Input::post()->raw('search_placeholder', 'Поиск по сайту...'),
            ],
            // Pro Max: секции top/bottom, контакты и сниппет.
            'topbar' => [
                'enabled' => Input::post()->bool('topbar_enabled'),
                'style' => Input::post()->raw('topbar_style', 'navy'),
                'show_mobile' => Input::post()->bool('topbar_mobile'),
                'show_border' => Input::post()->bool('topbar_border'),
                'height' => Input::post()->raw('topbar_height', 'normal'),
                'zones' => $parseZones('topbar_zones'),
            ],
            // Свой фон секции применяется только при включённом чекбоксе
            // «Свой фон» (input type=color всегда присылает значение).
            'middlebar' => [
                'height' => Input::post()->raw('middlebar_height', 'normal'),
                'bg' => Input::post()->bool('middlebar_bg_use') ? Input::post()->raw('middlebar_bg') : '',
            ],
            'bottombar' => [
                'height' => Input::post()->raw('bottombar_height', 'normal'),
                'bg' => Input::post()->bool('bottombar_bg_use') ? Input::post()->raw('bottombar_bg') : '',
                'zones' => $parseZones('bottombar_zones'),
            ],
            'shadow' => [
                'enabled' => Input::post()->bool('header_shadow'),
                'size' => Input::post()->raw('header_shadow_size', (string) HeaderConfig::DEFAULTS['shadow']['size']),
            ],
            'borders' => Input::post()->raw('borders', 'full'),
            'container_mode' => Input::post()->raw('container_mode', 'full'),
            'contacts' => [
                'phone' => Input::post()->raw('contact_phone', ''),
                'email' => Input::post()->raw('contact_email', ''),
            ],
            'snippet' => Input::post()->raw('snippet'),
            'styles' => [
                'nav_color' => Input::post()->bool('styles_nav_color_use') ? Input::post()->raw('styles_nav_color') : '',
                'nav_hover' => Input::post()->bool('styles_nav_hover_use') ? Input::post()->raw('styles_nav_hover') : '',
                'nav_active' => Input::post()->bool('styles_nav_active_use') ? Input::post()->raw('styles_nav_active') : '',
                'nav_color_transparent' => Input::post()->bool('styles_nav_color_transparent_use') ? Input::post()->raw('styles_nav_color_transparent') : '',
                'nav_hover_transparent' => Input::post()->bool('styles_nav_hover_transparent_use') ? Input::post()->raw('styles_nav_hover_transparent') : '',
                'nav_active_transparent' => Input::post()->bool('styles_nav_active_transparent_use') ? Input::post()->raw('styles_nav_active_transparent') : '',
                'nav_pill_bg' => Input::post()->bool('styles_nav_pill_bg_use') ? Input::post()->raw('styles_nav_pill_bg') : '',
                'nav_font_size' => Input::post()->raw('styles_nav_font_size', 'normal'),
                'nav_transform' => Input::post()->raw('styles_nav_transform', 'uppercase'),
                'nav_letter_spacing' => Input::post()->raw('styles_nav_letter_spacing', 'normal'),
                'nav_style_type' => Input::post()->raw('styles_nav_style_type', 'underline'),
                'nav_padding' => Input::post()->raw('styles_nav_padding', 'normal'),
                'nav_icon_pos' => Input::post()->raw('styles_nav_icon_pos', 'left'),
                'nav_gap' => Input::post()->raw('styles_nav_gap', '18'),
                'nav_overflow' => Input::post()->raw('styles_nav_overflow', 'adaptive'),
                'nav_item_dividers' => Input::post()->bool('styles_nav_item_dividers'),
                'nav_divider_color' => Input::post()->bool('styles_nav_divider_color_use')
                    ? Input::post()->raw('styles_nav_divider_color') : '',
                'nav_divider_color_transparent' => Input::post()->bool('styles_nav_divider_color_transparent_use')
                    ? Input::post()->raw('styles_nav_divider_color_transparent') : '',
                'nav_divider_width' => Input::post()->raw('styles_nav_divider_width', '1'),
                'nav_divider_height' => Input::post()->raw('styles_nav_divider_height', '18'),
                'hoverline_length' => Input::post()->raw('styles_hoverline_length', 'normal'),
                'hoverline_offset' => Input::post()->raw('styles_hoverline_offset', 'normal'),
                'hoverline_thickness' => Input::post()->raw('styles_hoverline_thickness', '2px'),
                'submenu_style' => Input::post()->raw('styles_submenu_style', 'lines'),
                'submenu_width' => Input::post()->raw('styles_submenu_width', 'normal'),
                'submenu_font_size' => Input::post()->raw('styles_submenu_font_size', '13.8'),
                'submenu_padding' => Input::post()->raw('styles_submenu_padding', 'normal'),
                'submenu_transform' => Input::post()->raw('styles_submenu_transform', 'none'),
                'submenu_radius' => Input::post()->raw('styles_submenu_radius', 'soft'),
                'submenu_shadow' => Input::post()->raw('styles_submenu_shadow', 'soft'),
                'submenu_divider' => Input::post()->raw('styles_submenu_divider', 'subtle'),
                'submenu_bg' => Input::post()->bool('styles_submenu_bg_use') ? Input::post()->raw('styles_submenu_bg') : '',
                'submenu_color' => Input::post()->bool('styles_submenu_color_use') ? Input::post()->raw('styles_submenu_color') : '',
                'submenu_hover' => Input::post()->bool('styles_submenu_hover_use') ? Input::post()->raw('styles_submenu_hover') : '',
                'submenu_divider_color' => Input::post()->bool('styles_submenu_divider_color_use') ? Input::post()->raw('styles_submenu_divider_color') : '',
                'topbar_bg' => Input::post()->bool('styles_topbar_bg_use') ? Input::post()->raw('styles_topbar_bg') : '',
                'topbar_text' => Input::post()->bool('styles_topbar_text_use') ? Input::post()->raw('styles_topbar_text') : '',
                'border_color' => Input::post()->bool('styles_border_color_use') ? Input::post()->raw('styles_border_color') : '',
                'border_width' => Input::post()->raw('styles_border_width'),
                'elements_gap' => Input::post()->raw('styles_elements_gap', 'normal'),
                'floating_radius' => Input::post()->int('styles_floating_radius', 18),
                'floating_opacity' => Input::post()->int('styles_floating_opacity', 25),
                'floating_gradient_angle' => Input::post()->int('styles_floating_gradient_angle', 135),
                'floating_blur' => Input::post()->int('styles_floating_blur', 14),
            ],
        ]);

        Flash::success('Настройки шапки сохранены.');
        Redirect::to('/admin/header');
    }
}
