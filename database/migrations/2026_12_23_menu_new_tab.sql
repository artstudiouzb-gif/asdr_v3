-- Произвольная ссылка меню может открываться в новой вкладке.
ALTER TABLE menu_items
    ADD COLUMN new_tab TINYINT(1) NOT NULL DEFAULT 0 AFTER url_value;
