/**
 * Help text of the delay field of the automatic reminder form (public/js/administratemail/reminders.js).
 */

global.translate = text => text;

const {
    buildReminderMessage,
} = require('../../../public/js/administratemail/reminders.js');

describe('buildReminderMessage', () => {
    it('explains that the expired invitation reminder counts the days from the expiration date', () => {
        expect(buildReminderMessage('9', 90)).toBe(
            'Saisir un nombre de jours (un rappel automatique peut être envoyé x jours après la date d’expiration d’une invitation de relecture restée sans réponse (au minimum 1 jour et au plus 90 jours : la relance s’arrête 90 jours après l’expiration)).'
        );
    });

    it('gives the day limit of the expired invitation reminder from the server constant', () => {
        expect(buildReminderMessage('9', 60)).toContain(
            'au plus 60 jours : la relance s’arrête 60 jours après l’expiration'
        );
    });

    it('keeps the help text of the unanswered invitation reminder', () => {
        expect(buildReminderMessage('0', 90)).toContain(
            'x jours après l’invitation'
        );
    });

    it('has no specific help text for an unknown type', () => {
        expect(buildReminderMessage('42', 90)).toBe(
            'Saisir un nombre de jours ().'
        );
    });
});
