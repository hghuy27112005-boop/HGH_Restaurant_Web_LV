import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { seatingAPI } from '../services/api';
import { selectionDetails } from '../utils/seating';
import SeatingPicker, { SeatingSummary } from './SeatingPicker';
import { Modal } from './Shared';

export default function SeatingSelection({ gallery, date, startTime, endTime, orderId = null, portionCount = 0, preferences, onPreferencesChange, selected, onSelectionChange, showStepTitle = true }) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState(null);
    const [confirming, setConfirming] = useState(false);
    const [status, setStatus] = useState({ busy: true, error: false });
    const [error, setError] = useState('');
    const [pickerVersion, setPickerVersion] = useState(0);
    const content = useRef(null);
    const version = useRef(0);
    const confirmingRef = useRef(false);
    const schedule = `${date}|${startTime}|${endTime}|${orderId || ''}|${portionCount}`;
    const open = draft !== null;
    const close = () => {
        if (confirmingRef.current) return;
        version.current += 1;
        setDraft(null);
        setError('');
    };
    useEffect(() => {
        version.current += 1;
        confirmingRef.current = false;
        setDraft(null); setConfirming(false); setError('');
        return () => { version.current += 1; };
    }, [schedule]);
    useEffect(() => {
        if (!open) return undefined;
        const opener = document.activeElement;
        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const frame = requestAnimationFrame(() => content.current?.querySelector('input, button')?.focus());
        const onKeyDown = (event) => {
            const panel = content.current?.closest('.page-modal-panel');
            const backdrop = panel?.closest('.page-modal-backdrop');
            if (!backdrop) return;
            const level = Number(backdrop.style.zIndex);
            if ([...document.querySelectorAll('.page-modal-backdrop')].some((element) => Number(element.style.zIndex) > level)) return;
            if (event.key === 'Escape') { event.preventDefault(); close(); }
            if (event.key !== 'Tab') return;
            const items = [...panel.querySelectorAll('a[href],button,input,select,textarea,summary,[tabindex]')]
                .filter((element) => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length > 0);
            const first = items[0]; const last = items.at(-1);
            if (!first) return;
            if (event.shiftKey && (document.activeElement === first || !panel.contains(document.activeElement))) {
                event.preventDefault(); last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !panel.contains(document.activeElement))) {
                event.preventDefault(); first.focus();
            }
        };
        document.addEventListener('keydown', onKeyDown);
        return () => {
            cancelAnimationFrame(frame);
            document.removeEventListener('keydown', onKeyDown);
            document.body.style.overflow = previousOverflow;
            if (opener?.isConnected) opener.focus();
        };
    }, [open]);
    const details = draft ? selectionDetails(draft.selected, gallery.data.tables, draft.preferences.guest_count, draft.preferences.together,
        draft.preferences.floor_mode === 'required' ? draft.preferences.floor : null) : null;
    const canConfirm = details?.valid && !gallery.loading && !gallery.error && !status.busy && !status.error && !status.blocked && !confirming;
    const confirm = async () => {
        if (!canConfirm || confirmingRef.current) return;
        const snapshot = draft;
        const requestVersion = ++version.current;
        confirmingRef.current = true; setConfirming(true); setError('');
        try {
            const { data } = await seatingAPI.review({ ...snapshot.preferences, tables: snapshot.selected, date, start_time: startTime, end_time: endTime, order_id: orderId, portion_count: portionCount });
            if (requestVersion !== version.current) return;
            if (snapshot.selected.some((number) => data.occupied_tables.includes(number))) {
                setDraft({ ...snapshot, selected: snapshot.selected.filter((number) => !data.occupied_tables.includes(number)) });
                setStatus({ busy: true, error: false }); setPickerVersion((value) => value + 1);
                setError('seating.selectionOccupied');
                return;
            }
            if (!data.allowed) {
                setError(`seating.reviewReason_${data.reason}`);
                setStatus({ busy: true, error: false }); setPickerVersion((value) => value + 1);
                return;
            }
            onPreferencesChange({ ...snapshot.preferences, guest_count: Number(snapshot.preferences.guest_count) });
            onSelectionChange([...snapshot.selected]);
            setDraft(null);
        } catch {
            if (requestVersion === version.current) setError('seating.error');
        } finally {
            if (requestVersion === version.current) { confirmingRef.current = false; setConfirming(false); }
        }
    };
    return <section className="restaurant-gallery space-y-3">
        {showStepTitle && <h3 className="text-lg font-bold text-red-600">{t('seating.step2')}</h3>}
        {selected.length ? <SeatingSummary numbers={selected} tables={gallery.data.tables} preferences={preferences} />
            : <p className="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm text-gray-600">{t('seating.notSelected')}</p>}
        <button type="button" disabled={gallery.loading || gallery.error} className="rounded-lg bg-red-600 px-4 py-3 font-semibold text-white disabled:opacity-50" onClick={() => {
            setStatus({ busy: true, error: false }); setError('');
            setDraft({ preferences: { ...preferences }, selected: [...selected] });
        }}>{t(selected.length ? 'seating.changeSelection' : 'seating.openSelection')}</button>
        {gallery.loading && <p role="status" className="text-sm">{t('restaurant.loading')}</p>}
        {gallery.error && <div role="alert"><p className="text-sm text-red-600">{t('restaurant.loadError')}</p><button type="button" className="mt-2 underline" onClick={gallery.reload}>{t('restaurant.retry')}</button></div>}
        {draft && <Modal isOpen title={t('seating.selectionTitle')} dialogLabel={t('seating.selectionTitle')} className="seating-picker-dialog max-w-6xl" showHeaderClose onClose={close}
            onConfirm={confirm} confirmDisabled={!canConfirm} confirmText={t(confirming ? 'seating.finding' : 'seating.confirmSelection')} cancelText={t('restaurant.cancel')}
            footerStart={<div className="text-sm font-semibold" aria-live="polite"><p>{t('seating.summary', { count: draft.selected.length, capacity: details.capacity, guests: draft.preferences.guest_count || 0 })}</p>{status.reviewing && <p className="text-xs text-gray-600">{t('seating.reviewing')}</p>}{status.blocked && <p className="text-xs text-red-600">{t('seating.reviewBlocked')}</p>}</div>}>
            <div ref={content} className="restaurant-gallery">
                <p className="mb-4 text-sm text-gray-600">{t('seating.draftHint')}</p>
                {error && <p role="alert" className="mb-3 rounded-lg border border-red-600 p-3 text-sm text-red-600">{t(error)}</p>}
                <SeatingPicker key={pickerVersion} gallery={gallery} date={date} startTime={startTime} endTime={endTime} orderId={orderId} portionCount={portionCount} embedded onStatusChange={setStatus}
                    preferences={draft.preferences} selected={draft.selected}
                    onPreferencesChange={(value) => { if (!confirmingRef.current) setDraft((current) => current ? { ...current, preferences: value } : current); }}
                    onSelectionChange={(value) => { if (!confirmingRef.current) setDraft((current) => current ? { ...current, selected: value } : current); }} />
            </div>
        </Modal>}
    </section>;
}
