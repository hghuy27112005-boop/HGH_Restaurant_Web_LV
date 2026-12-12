import React from 'react';
import { useTranslation } from 'react-i18next';
import { Modal } from '../../components/Shared';
import { localizedInventoryText } from './inventoryUtils';

export default function InventoryErrorModal({ error, onClose }) {
    const { t, i18n } = useTranslation();
    return <Modal isOpen={Boolean(error)} title={t('inventory.errorTitle')} dialogLabel={t('inventory.errorTitle')} cancelText={t('inventory.close')} onClose={onClose} showHeaderClose footerAlign="start" zIndexOverride={200}>
        <p className="inventory-error-content">{localizedInventoryText(error, i18n.resolvedLanguage?.startsWith('en'))}</p>
    </Modal>;
}
