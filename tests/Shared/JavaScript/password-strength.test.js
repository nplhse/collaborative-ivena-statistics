// Tests of the password strength meter and its policy hints (#1822). Run with `npm run test:js`.
import assert from 'node:assert/strict';
import { describe, it } from 'node:test';

import { estimateStrength, evaluatePassword } from '../../../assets/lib/password-strength.js';

// The policy of UserPasswordConstraints::clientConfig(): Length(min: 8) and PasswordStrength(minScore: WEAK = 1)
// on the server, five strength levels (0 very weak to 4 very strong).
const policy = { minLength: 8, maxLength: 4096, minStrengthScore: 1, strengthLevelCount: 5 };

// Entropy as in Symfony's PasswordStrengthValidator: distinct characters × log2(pool) + repeats × log2(distinct).
// Pools: lower case 26, upper case 26, digits 10, symbols 33. Levels from 60 / 80 / 100 / 120 bits.
describe('password strength: levels', () => {
    const levels = [
        // password, level, entropy worked out by hand
        ['', 0, 'empty'],
        ['aaaaaaaa', 0, '1 × log2(26) = 4.7'],
        ['abcdefgh', 0, '8 × log2(26) = 37.6'],
        ['abcdefghijklm', 1, '13 × log2(26) = 61.1'],
        ['Abcdefghij12!', 2, '13 × log2(95) = 85.4'],
        ['Abcdefghijk123!?', 3, '16 × log2(95) = 105.1'],
        ['Abcdefghijklmn123!?', 4, '19 × log2(95) = 124.8'],
    ];

    for (const [password, level, entropy] of levels) {
        it(`rates "${password}" as level ${level} (${entropy})`, () => {
            assert.equal(estimateStrength(password), level);
        });
    }

    it('counts repeated characters with log2 of the distinct ones', () => {
        // 13 × log2(26) + 13 × log2(13) = 61.1 + 48.1 = 109.2
        assert.equal(estimateStrength('abcdefghijklmabcdefghijklm'), 3);
    });
});

describe('password strength: policy hints', () => {
    const hints = [
        // password, minimum length met, minimum strength met
        ['Ab1!', false, false],
        ['aaaaaaaaaaaa', true, false],
        ['abcdefghijklm', true, true],
    ];

    for (const [password, minLength, strength] of hints) {
        it(`marks the hints for "${password}" as length ${minLength}, strength ${strength}`, () => {
            const { checks, requirementsMet } = evaluatePassword(password, policy);

            assert.deepEqual(checks, { min_length: minLength, strength });
            assert.equal(requirementsMet, minLength && strength);
        });
    }
});

describe('password strength: meter', () => {
    it('shows an empty red bar without a password', () => {
        const { percent, label, barClass } = evaluatePassword('', policy);

        assert.deepEqual(
            { percent, label, barClass },
            { percent: 0, label: 'none', barClass: 'bg-danger' },
        );
    });

    it('shows a weak password that misses the strength rule in red with its level', () => {
        const { percent, label, barClass } = evaluatePassword('aaaaaaaaaaaa', policy);

        // level 0 of 5: (0 + 1) / 5
        assert.deepEqual(
            { percent, label, barClass },
            { percent: 20, label: 'strength', barClass: 'bg-danger' },
        );
    });

    it('calls a weak password that meets the rules acceptable', () => {
        const { percent, label, barClass } = evaluatePassword('abcdefghijklm', policy);

        // level 1 of 5: (1 + 1) / 5
        assert.deepEqual(
            { percent, label, barClass },
            { percent: 40, label: 'acceptable', barClass: 'bg-success' },
        );
    });

    it('shows the own level of an acceptable password under a lower minimum strength', () => {
        const lenient = { minLength: 8, minStrengthScore: 0, strengthLevelCount: 5 };

        const { percent, label, barClass } = evaluatePassword('aaaaaaaa', lenient);

        // level 0 of 5: (0 + 1) / 5; the minimum (0 + 1) / 5 does not raise it
        assert.deepEqual(
            { percent, label, barClass },
            { percent: 20, label: 'acceptable', barClass: 'bg-success' },
        );
    });

    it('shows the level of a password that meets the rules from "medium" on', () => {
        const { percent, label, barClass } = evaluatePassword('Abcdefghij12!', policy);

        // level 2 of 5: (2 + 1) / 5
        assert.deepEqual(
            { percent, label, barClass },
            { percent: 60, label: 'strength', barClass: 'bg-success' },
        );
    });

    const missedLength = [
        // password, level, bar
        ['Abcdefghij12!', 2, 'bg-warning'],
        ['Abcdefghijk123!?', 3, 'bg-success'],
    ];

    for (const [password, level, barClass] of missedLength) {
        it(`colours a level ${level} password that is too short as ${barClass}`, () => {
            const strict = { minLength: 20, minStrengthScore: 1, strengthLevelCount: 5 };

            const evaluation = evaluatePassword(password, strict);

            assert.deepEqual(
                {
                    requirementsMet: evaluation.requirementsMet,
                    label: evaluation.label,
                    barClass: evaluation.barClass,
                },
                { requirementsMet: false, label: 'strength', barClass },
            );
        });
    }
});
