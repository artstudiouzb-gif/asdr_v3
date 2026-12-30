const path = require('path');
const { test, expect } = require('@playwright/test');

// Итог отправки обязан дойти до диктора: форма после успеха исчезает вместе с
// фокусом, а сообщение об ошибке стоит над формой, тогда как кнопка — под ней.
const FORMS_JS = path.join(__dirname, '../../public/assets/js/forms.js');

async function openForm(page, answer) {
    await page.route('http://form.test/**', (route) => {
        if (!route.request().url().endsWith('/submit')) {
            return route.fulfill({ contentType: 'text/html', body: `<!doctype html><div>
                <form class="block-form__form" action="/submit"><div class="block-form__field">
                <input id="mail" name="mail"></div><button class="block-form__submit">OK</button></form></div>` });
        }
        return answer === null
            ? route.abort()
            : route.fulfill({ contentType: 'application/json', body: JSON.stringify(answer) });
    });
    await page.goto('http://form.test/');
    await page.addScriptTag({ path: FORMS_JS });
    await page.click('.block-form__submit');
}

test('форма: благодарность получает фокус', async ({ page }) => {
    await openForm(page, { ok: true, message: 'Готово' });
    const thanks = page.locator('.block-form__thanks');
    await expect(thanks).toHaveAttribute('role', 'status');
    await expect(thanks).toBeFocused();
});

test('форма: сбой сети объявляется и получает фокус', async ({ page }) => {
    await openForm(page, null);
    const message = page.locator('.block-form__message');
    await expect(message).toHaveAttribute('role', 'alert');
    await expect(message).toBeFocused();
});

test('форма: ошибка поля ставит фокус на поле', async ({ page }) => {
    await openForm(page, { ok: false, message: 'Проверьте', errors: { mail: 'Плохой адрес' } });
    await expect(page.locator('#mail')).toBeFocused();
    await expect(page.locator('.block-form__message')).toHaveAttribute('role', 'alert');
});
