import assert from 'node:assert/strict';
import { test } from 'node:test';
import { limitProblem } from '../../resources/js/file-limits.js';

const limits = { maxFiles: '2', maxBytes: '100', maxTotal: '150', tooMany: 'too many', tooLarge: 'too large' };
const files = (...sizes) => sizes.map((size) => ({ size }));

test('files within the limits have no problem', () => {
    assert.equal(limitProblem(files(), limits), '');
    assert.equal(limitProblem(files(100, 50), limits), '');
});

test('too many files, one large file and a large total are told apart', () => {
    assert.equal(limitProblem(files(1, 1, 1), limits), 'too many');
    assert.equal(limitProblem(files(101), limits), 'too large');
    assert.equal(limitProblem(files(80, 80), limits), 'too large');
});

test('no total limit means only single files are checked', () => {
    assert.equal(limitProblem(files(100, 100), { ...limits, maxTotal: '0' }), '');
});
