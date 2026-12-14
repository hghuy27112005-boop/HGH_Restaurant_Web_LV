export function budgetThousandsCeil(value, english = false) {
    if (value == null || !/^\d+(\.\d+)?$/.test(String(value))) return null;
    const [whole, fraction = ''] = String(value).split('.');
    const scale = 10n ** BigInt(fraction.length);
    const raw = BigInt(whole) * scale + BigInt(fraction || '0');
    // One hundredth of a thousand dong is 10 dong. Use exact ceiling, not float rounding.
    const hundredths = (raw + 10n * scale - 1n) / (10n * scale);
    const decimals = String(hundredths % 100n).padStart(2,'0').replace(/0+$/,'');
    return String(hundredths / 100n) + (decimals ? (english ? '.' : ',') + decimals : '');
}
