/**
 * Test suite for public/js/administratepaper/doi-refusal-message.js
 */

const {
    doiRefusalMessage,
} = require('../../../public/js/administratepaper/doi-refusal-message');

describe('doiRefusalMessage', () => {
    afterEach(() => {
        delete global.translate;
    });

    test.each([
        [400, 'Rechargez la page et réessayez.'],
        [403, "Vous n'avez pas les droits suffisants pour modifier le DOI de cet article."],
        [404, "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."],
    ])('explains a %i refusal', (status, message) => {
        expect(doiRefusalMessage(status)).toBe(message);
    });

    test.each([0, 500, 503])('has no message for a %i answer', status => {
        expect(doiRefusalMessage(status)).toBeNull();
    });

    test('translates the message', () => {
        global.translate = jest.fn(message => `[en] ${message}`);

        expect(doiRefusalMessage(400)).toBe('[en] Rechargez la page et réessayez.');
    });
});
