Источник: https://github.com/nextlevelbuilder/ui-ux-pro-max-skill, MIT,
тег v2.15.0 (коммит a38d04c3d5c298c851dbe5e6ee1965ee3de42cb5), каталог
`.claude/skills/ui-ux-pro-max`. Остальные шесть навыков того же репозитория
(баннеры, слайды, бренд, shadcn) не взяты: к сайту они не относятся.

Файлы взяты без правок. Не скопировано то, что нужно только сопровождению
самого навыка и поиском не читается: `scripts/tests/`,
`data/phosphor-icons-upstream.json`, `data/google-font-licenses.json`
(без них `scripts/validate_data.py` не проходит — он наш поиск не касается).

Вызов отсюда, а не через `${CLAUDE_PLUGIN_ROOT}` из SKILL.md (навык лежит в
проекте, а не плагином):

    python3 -B .claude/skills/ui-ux-pro-max/scripts/search.py "error summary" --domain ux

Обновление: `git ls-remote --tags <репозиторий> | sort -V` (без `-V` теги идут
по алфавиту, и v2.9 оказывается «новее» v2.15), заменить файлы, поправить тег.

Правила проекта важнее этого навыка. Расхождения:
- `--design-system` и `--persist` не применяем: система уже есть
  (`docs/DESIGN_PLAN.md`), второй источник правды не заводим;
- палитра и акцент — из админки (`--color-accent`), шрифты — каталог
  `DesignSettings` с кириллицей Ғғ Ққ Ҳҳ; советуемый навыком Atkinson
  Hyperlegible кириллицы не имеет;
- GSAP, Tailwind, React и `@import` Google Fonts — мимо: внешних зависимостей
  времени выполнения у сайта нет;
- точки перелома — общая шкала проекта, а не 375/768/1024.
Полезная часть — `--domain ux` (правила WCAG 2.2, формы, перенос текста).
