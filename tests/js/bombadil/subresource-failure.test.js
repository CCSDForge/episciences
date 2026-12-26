const {
    subresourceFailure,
} = require('../../bombadil/helpers/subresource-failure.cjs');

describe('subresourceFailure', () => {
    test.each([
        [500, 'xmlhttprequest', 'server-error'],
        [503, 'img', 'server-error'],
        [500, 'other', 'server-error'],
        [404, 'xmlhttprequest', 'broken'],
        [404, 'script', 'broken'],
        [404, 'other', 'broken'],
        [403, 'xmlhttprequest', 'broken'],
        [403, 'fetch', 'broken'],
        [403, 'css', 'broken'],
        [499, 'script', 'broken'],
        [403, 'iframe', null],
        [403, '', null],
        [399, 'script', null],
        [200, 'xmlhttprequest', null],
        // status hidden by the browser
        [0, 'img', null],
    ])('%i on "%s" gives %s', (status, initiator, expected) => {
        expect(subresourceFailure(status, initiator)).toBe(expected);
    });
});
