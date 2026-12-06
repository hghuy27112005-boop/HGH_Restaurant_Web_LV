import assert from 'node:assert/strict';
import test from 'node:test';
import i18n from '../src/i18n.js';

test('modal translation preserves booking times and labels containing colons', async () => {
    const translate = (value) => i18n.t(value, { ns: 'legacy', keySeparator: false });

    for (const language of ['vi', 'en']) {
        await i18n.changeLanguage(language);

        for (const time of ['00:00', '09:05', '18:00', '20:30', '23:59', '18:00 - 20:30']) {
            assert.equal(translate(time), time);
        }

        const labels = language === 'vi' ? ['Bàn:', 'Giờ:'] : ['Table:', 'Time:'];
        for (const [index, key] of ['Bàn:', 'Giờ:'].entries()) {
            assert.equal(translate(key), labels[index]);
            // Modal also translates strings already translated by OrdersPage.
            assert.equal(translate(translate(key)), labels[index]);
        }

        const dateLabel = i18n.t('common.dateLabel');
        assert.ok(dateLabel.endsWith(':'));
        assert.equal(translate(dateLabel), dateLabel);
        assert.equal(translate('01/12/2026'), '01/12/2026');
    }
});
