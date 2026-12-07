/**
 * Evaluation behind the password strength meter (#1822). The policy comes from
 * `UserPasswordConstraints::clientConfig()`; the server checks the same rules with `Length` and `PasswordStrength`.
 */

const utf8 = new TextEncoder();

/**
 * Mirrors Symfony\Component\Validator\Constraints\PasswordStrengthValidator::estimateStrength().
 *
 * The server counts the bytes of the UTF-8 string (`strlen`, `count_chars`), so this counts UTF-8 bytes as well, not
 * UTF-16 code units: `ä` is two bytes from 128 on (#2266).
 *
 * @param {string} password
 *
 * @returns {0|1|2|3|4}
 */
export function estimateStrength(password) {
    const bytes = utf8.encode(password);
    const length = bytes.length;

    if (0 === length) {
        return 0;
    }

    const charCounts = {};
    for (const chr of bytes) {
        charCounts[chr] = (charCounts[chr] ?? 0) + 1;
    }

    const chars = Object.keys(charCounts).length;
    let control = 0;
    let digit = 0;
    let upper = 0;
    let lower = 0;
    let symbol = 0;
    let other = 0;

    for (const chrKey of Object.keys(charCounts)) {
        const chr = Number(chrKey);

        if (chr < 32 || 127 === chr) {
            control = 33;
        } else if (chr >= 48 && chr <= 57) {
            digit = 10;
        } else if (chr >= 65 && chr <= 90) {
            upper = 26;
        } else if (chr >= 97 && chr <= 122) {
            lower = 26;
        } else if (chr >= 128) {
            other = 128;
        } else {
            symbol = 33;
        }
    }

    const pool = lower + upper + digit + symbol + control + other;
    const entropy =
        chars * (Math.log(pool) / Math.log(2)) + (length - chars) * (Math.log(chars) / Math.log(2));

    if (entropy >= 120) {
        return 4;
    }

    if (entropy >= 100) {
        return 3;
    }

    if (entropy >= 80) {
        return 2;
    }

    if (entropy >= 60) {
        return 1;
    }

    return 0;
}

/**
 * What the meter and the policy hints show for a password.
 *
 * - `checks`: one entry per hint (`data-password-strength-requirement-param`).
 * - `label`: `'none'` (empty password), `'acceptable'` (the rules are met, but the strength is below "medium") or
 *   `'strength'` (the label of the strength level).
 * - `barClass`: the Bootstrap background of the meter bar.
 *
 * @param {string} password
 * @param {{minLength: number, minStrengthScore: number, strengthLevelCount?: number}} policy
 *
 * @returns {{strength: number, checks: {min_length: boolean, strength: boolean}, requirementsMet: boolean,
 *     percent: number, label: 'none'|'acceptable'|'strength', barClass: 'bg-danger'|'bg-warning'|'bg-success'}}
 */
export function evaluatePassword(password, policy) {
    const strength = estimateStrength(password);
    const levelCount = policy.strengthLevelCount ?? 5;
    const checks = {
        // `Length` counts characters (`mb_strlen`), i.e. code points: an emoji counts once, not as two code units.
        min_length: [...password].length >= policy.minLength,
        strength: strength >= policy.minStrengthScore,
    };
    const requirementsMet = checks.min_length && checks.strength;
    const result = { strength, checks, requirementsMet };

    if (0 === password.length) {
        return { ...result, percent: 0, label: 'none', barClass: 'bg-danger' };
    }

    const percent = Math.round(((strength + 1) / levelCount) * 100);

    if (requirementsMet) {
        if (strength >= 2) {
            return { ...result, percent, label: 'strength', barClass: 'bg-success' };
        }

        // Accepted by the server: the bar shows at least the minimum level.
        const minimum = Math.round(((policy.minStrengthScore + 1) / levelCount) * 100);

        return {
            ...result,
            percent: Math.max(percent, minimum),
            label: 'acceptable',
            barClass: 'bg-success',
        };
    }

    let barClass = 'bg-success';
    if (strength <= 1) {
        barClass = 'bg-danger';
    } else if (strength === 2) {
        barClass = 'bg-warning';
    }

    return { ...result, percent, label: 'strength', barClass };
}
