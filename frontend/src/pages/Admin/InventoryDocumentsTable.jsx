import React from 'react';
import {useTranslation} from 'react-i18next';

export default function InventoryDocumentsTable({documents, loading, busy, onPdf, onCorrection, onEdit, onTransition}) {
    const {t} = useTranslation();
    const tr = key => t(`inventory.${key}`);
    return <div className="inventory-catalog-scroll"><table className="inventory-documents-table"><thead><tr>{['documentCode','documentKind','statusColumn','documentCreated','actionsColumn'].map(key => <th key={key}>{tr(key)}</th>)}</tr></thead><tbody>
        {documents.map(document => <tr key={document.id}>
                    <td>{document.code}</td><td>{tr(document.kind)}</td><td><span className="inventory-status">{tr(document.status)}</span></td>
                    <td>{document.document_date_display || '—'}</td><td><div className="inventory-row-actions">
                        {document.status === 'confirmed' && <button type="button" disabled={busy} onClick={() => onPdf(document)}>{tr('pdf')}</button>}
                        {document.status === 'confirmed' && <button type="button" className="inventory-action-discontinue" disabled={busy} onClick={() => onCorrection(document)}>{tr('correction')}</button>}
                        {document.status === 'draft' && <><button type="button" disabled={busy} onClick={() => onEdit(document)}>{tr('edit')}</button><button type="button" disabled={busy} onClick={() => onTransition(document, 'confirm')}>{tr('confirm')}</button><button type="button" disabled={busy} onClick={() => onTransition(document, 'cancel')}>{tr('cancel')}</button></>}
                    </div></td>
                </tr>)}
        {!loading && !documents.length && <tr><td colSpan={5}>{tr('empty')}</td></tr>}
    </tbody></table></div>;
}
