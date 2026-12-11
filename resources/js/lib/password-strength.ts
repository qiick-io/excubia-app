type PasswordStrength = {
    progress: number;
    level: 'weak' | 'medium' | 'strong';
};

/** The strong policy's minimum (qiick/laravel-access), the only one Excubia offers. */
const STRONG_LENGTH = 15;
const MEDIUM_LENGTH = 12;

/**
 * Estimates strength for the advisory meter shown while creating an account. Length only, in
 * characters like the server: NIST SP 800-63B-4 drops composition rules, so mixing character
 * classes earns nothing.
 */
export function evaluatePasswordStrength(value: string): PasswordStrength {
    // Code points, like the server's mb_strlen(), not UTF-16 units or graphemes.
    const length = Array.from(value).length;
    const level =
        length >= STRONG_LENGTH
            ? 'strong'
            : length >= MEDIUM_LENGTH
              ? 'medium'
              : 'weak';

    return {
        progress: Math.round(
            (Math.min(length, STRONG_LENGTH) / STRONG_LENGTH) * 100,
        ),
        level,
    };
}
