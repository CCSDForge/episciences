const { test, expect } = require('../../fixtures/e2e-fixtures');
const {
    submitArxivPaper,
    openPaperManagement,
    statusPanel,
} = require('../../helpers/editorial-workflow');
const { waitForModalOpened } = require('../../helpers/modal');

const AUTHOR_EMAIL = 'e2e_author@example.org';

const waitForEditor = (page, fieldId) =>
    page.waitForFunction(
        id => Boolean(window.tinymce?.get(id)?.initialized),
        fieldId,
        { timeout: 15000 }
    );

/**
 * Types a text in the editor of a field, once it is initialised.
 */
async function setEditorContent(page, fieldId, html) {
    await waitForEditor(page, fieldId);
    await page.evaluate(
        ([id, content]) => window.tinymce.get(id).setContent(content),
        [fieldId, html]
    );
}

const editorContent = (page, fieldId) =>
    page.evaluate(
        id => window.tinymce.get(id).getContent({ format: 'text' }),
        fieldId
    );

/**
 * Confirmation message: its text is also in the region announced to screen readers.
 */
const toast = (page, text) => page.locator('#toast-container').getByText(text);

/**
 * Shows the fields of a language: a journal with one language has no tab.
 */
async function showLanguage(modal, language, languages) {
    if (languages.length > 1) {
        await modal.locator(`#${language}_tab`).click();
    }
}

test.describe('Variants of the refusal template', () => {
    test('a paper is rejected with a variant, whose type is kept in the history', async ({
        authorPage,
        adminPage,
        mailpit,
    }) => {
        test.setTimeout(120000);
        const name = `E2E out of scope ${Date.now()}`;
        const variantRow = adminPage.locator('.mail-template-variant', {
            hasText: name,
        });
        const modal = adminPage.locator('#modal-box');
        const docid = await submitArxivPaper(authorPage, {
            arxivId: '1508.04025',
        });

        await test.step('an incomplete variant is not sent', async () => {
            await adminPage.goto('administratemail/templates');
            await adminPage
                .getByRole('button', { name: /^Add a variant/ })
                .click();
            await expect(modal.getByLabel('Rejection type')).toBeVisible();
            await waitForModalOpened(modal);
            await modal.locator('#submit-modal').click();

            await expect(modal.getByLabel('Rejection type')).toBeFocused();
            await expect(
                modal.getByLabel('Rejection type')
            ).toHaveAccessibleDescription(/This field is required/);
        });

        await test.step('the variant is added in every language', async () => {
            await modal
                .getByLabel('Rejection type')
                .selectOption('desk_reject');
            const languages = await modal
                .locator('.tab-pane')
                .evaluateAll(panes =>
                    panes.map(pane => pane.id.replace(/_form$/, ''))
                );
            for (const language of languages) {
                await showLanguage(modal, language, languages);
                await modal.locator(`#${language}-name`).fill(name);
                await modal
                    .locator(`#${language}-subject`)
                    .fill('%%ARTICLE_ID%% is out of scope');
                await setEditorContent(
                    adminPage,
                    `${language}-body`,
                    '<p>Out of the scope of the journal: %%ARTICLE_TITLE%%</p>'
                );
            }
            await modal.locator('#submit-modal').click();

            await expect(
                toast(adminPage, 'The variant has been added')
            ).toBeVisible();
            await expect(variantRow).toContainText('Desk reject');
        });

        try {
            const refusal = adminPage.locator('.refusal-modal');
            const choice = refusal.getByLabel('Rejection template');
            const subject = refusal.locator('#refusalsubject');

            await test.step('choosing the variant fills in the subject and the message', async () => {
                const panel = await openPaperManagement(adminPage, docid);
                await panel
                    .getByRole('button', { name: 'Change article status' })
                    .click();
                await panel.locator('a[data-target=".refusal-modal"]').click();
                await waitForEditor(adminPage, 'refusalmessage');
                await choice.selectOption({ label: `${name} (Desk reject)` });

                await expect(subject).toHaveValue(`${docid} is out of scope`);
                expect(
                    await editorContent(adminPage, 'refusalmessage')
                ).toContain('Out of the scope of the journal');
                await expect(
                    refusal
                        .getByRole('status')
                        .filter({ hasText: 'have been replaced' })
                ).toHaveCount(1);
            });

            await test.step('a text typed by the user is not replaced without asking', async () => {
                const variant = await choice.inputValue();
                await subject.fill('My own subject');
                await choice.selectOption('');
                await adminPage
                    .locator('.bootbox')
                    .getByRole('button', { name: 'Cancel' })
                    .click();

                await expect(adminPage.locator('.bootbox')).toHaveCount(0);
                await expect(subject).toHaveValue('My own subject');
                await expect(choice).toHaveValue(variant);
                await expect(choice).toBeFocused();
                await expect(adminPage.locator('body')).toHaveClass(
                    /modal-open/
                );
                await subject.fill(`#${docid} is out of scope`);
            });

            await test.step('the paper is rejected and the type and the name are in its history', async () => {
                await refusal.locator('button.submit-modal').click();
                await adminPage.waitForURL(
                    new RegExp(`administratepaper/view(/id/|\\?id=)${docid}`)
                );
                await expect(statusPanel(adminPage)).toContainText('Rejected');
                await expect(
                    adminPage.locator('.log-status', {
                        hasText: `Desk reject - ${name}`,
                    })
                ).toHaveCount(1);
            });

            await test.step('the author receives the text of the variant', async () => {
                const message = await mailpit.waitForEmail({
                    to: AUTHOR_EMAIL,
                    subjectContains: [`#${docid} `, 'is out of scope'],
                });
                expect(JSON.stringify(message)).toContain(
                    'Out of the scope of the journal'
                );
            });
        } finally {
            await test.step('the variant is deleted', async () => {
                await adminPage.goto('administratemail/templates');
                await variantRow
                    .getByRole('button', { name: 'Remove the variant' })
                    .click();
                await adminPage
                    .locator('.bootbox')
                    .getByRole('button', { name: 'OK' })
                    .click();
                await expect(
                    toast(adminPage, 'The variant has been deleted')
                ).toBeVisible();
                await expect(variantRow).toHaveCount(0);
            });
        }

        await test.step('the history keeps the type and the name of the deleted variant', async () => {
            await openPaperManagement(adminPage, docid);
            await expect(
                adminPage.locator('.log-status', {
                    hasText: `Desk reject - ${name}`,
                })
            ).toHaveCount(1);
        });
    });

    test('a template cannot be saved without its texts', async ({
        adminPage,
    }) => {
        const modal = adminPage.locator('#modal-box');
        await adminPage.goto('administratemail/templates');
        await adminPage
            .locator('#templates [data-edit-url*="/edittemplate"]')
            .first()
            .click();
        await waitForModalOpened(modal);
        const name = modal.locator('.tab-pane.active input[id$="-name"]');
        const body = modal.locator('.tab-pane.active textarea');
        const bodyId = await body.getAttribute('id');
        await name.fill('');
        await modal.locator('.tab-pane.active input[id$="-subject"]').fill('');
        await setEditorContent(adminPage, bodyId, '');
        await modal.locator('#submit-modal').click();

        await expect(modal.getByText('This field is required')).toHaveCount(3);
        await expect(name).toBeFocused();
        await expect(modal).toBeVisible();
    });
});
