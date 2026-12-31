const { expect } = require('@playwright/test');

/**
 * Waits until the shared modal is fully opened. Bootstrap moves the focus to the modal at the end of its opening
 * transition: a field filled before that loses the focus, and the text typed in it.
 * To be called before any action in the modal, which would move the focus out of it.
 * @param {import('@playwright/test').Locator} modal the modal element (#modal-box), not its content
 */
async function waitForModalOpened(modal) {
    await expect(modal).toBeFocused();
}

module.exports = { waitForModalOpened };
