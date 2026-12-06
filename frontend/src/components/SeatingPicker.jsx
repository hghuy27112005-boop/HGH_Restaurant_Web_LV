import React, { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { seatingAPI } from '../services/api';
import { Modal } from './Shared';
import { PhotoGallery, localizedRestaurantText } from './RestaurantGallery';
import { zoneKey, selectionDetails } from '../utils/seating';
import useSeatingReview from '../hooks/useSeatingReview';

export const defaultSeatingPreferences = { guest_count: 1, together: true, floor: null, floor_mode: 'prefer', preferred_type_id: null, priority: 'fit' };
const control = 'mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-sm text-gray-800';
const selectControl = `${control} text-[13px]`;
const button = 'rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold disabled:opacity-50';

export function SeatingSummary({ numbers, tables, preferences }) {
    const { t } = useTranslation();
    const info = selectionDetails(numbers, tables, preferences.guest_count, preferences.together, preferences.floor_mode === 'required' ? preferences.floor : null);
    return <div className="restaurant-gallery space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm" aria-live="polite">
        <h4 className="font-bold">{t('seating.selectedTables')}</h4>
        <p>{t('seating.summary', { count: numbers.length, capacity: info.capacity, guests: preferences.guest_count || 0 })}</p>
        {info.selected.map((table) => <p key={table.table_number}>{t('seating.table', { number: table.table_number })} · {t(`seating.floor${table.floor}`)} · {t('seating.zone', { zone: table.zone_code || '—' })}</p>)}
        {numbers.length > 1 && !info.nearby && <p className="font-semibold text-red-600">{t('seating.confirmSplit')}</p>}
        {info.redundant && <div role="alert" className="space-y-1 text-red-600"><p className="font-bold">{t('seating.redundantTitle')}</p><p>{t('seating.redundantMessage')}</p></div>}
    </div>;
}

export default function SeatingPicker({ gallery, date, startTime, endTime, orderId = null, portionCount = 0, preferences, onPreferencesChange, selected, onSelectionChange, embedded = false, onStatusChange }) {
    const { t, i18n } = useTranslation();
    const [mode, setMode] = useState('help');
    const [floor, setFloor] = useState(0);
    const [view, setView] = useState('plan');
    const [busy, setBusy] = useState(true);
    const [error, setError] = useState(false);
    const [occupied, setOccupied] = useState([]);
    const [options, setOptions] = useState([]);
    const [optionsKey, setOptionsKey] = useState('');
    const [refresh, setRefresh] = useState(0);
    const [showOptions, setShowOptions] = useState(false);
    const [preview, setPreview] = useState(null);
    const [highlight, setHighlight] = useState([]);
    const [notice, setNotice] = useState('');
    const [pending, setPending] = useState(null);
    const review = useSeatingReview({ date, startTime, endTime, orderId, portionCount, preferences, selected, revision: refresh });
    useEffect(() => { onStatusChange?.({ busy: busy || review.busy, error: error || review.error, blocked: review.blocked, reviewing: review.busy }); }, [busy, error, review.busy, review.error, review.blocked, onStatusChange]);
    useEffect(() => { if (review.result) setOccupied(review.result.occupied_tables); }, [review.result]);
    const current = useRef({ preferences, selected, onSelectionChange });
    current.current = { preferences, selected, onSelectionChange };
    const key = JSON.stringify(preferences);
    const schedule = `${date}|${startTime}|${endTime}|${orderId || ''}|${portionCount}`;
    useEffect(() => {
        let active = true;
        const snapshot = current.current.preferences;
        setBusy(true); setError(false); setPending(null); setPreview(null); setOptions([]);
        seatingAPI.suggest({ ...snapshot, date, start_time: startTime, end_time: endTime, order_id: orderId, portion_count: portionCount })
            .then(({ data }) => {
                if (!active) return;
                setOccupied(data.occupied_tables);
                setOptions(data.suggestions);
                setOptionsKey(JSON.stringify(snapshot));
                const remaining = current.current.selected.filter((number) => !data.occupied_tables.includes(number));
                if (remaining.length !== current.current.selected.length) {
                    current.current.onSelectionChange(remaining);
                    setNotice('seating.occupied');
                }
            }).catch(() => { if (active) setError(true); })
            .finally(() => { if (active) setBusy(false); });
        return () => { active = false; };
    }, [schedule, refresh]);
    useEffect(() => { setPending(null); }, [key, schedule, selected.join(',')]);
    const update = (field, value) => { onPreferencesChange({ ...preferences, [field]: value }); setNotice(''); };
    const tables = gallery.data.tables;
    const floorTables = tables.filter((table) => table.floor === floor).sort((a, b) => (a.map_y ?? 0) - (b.map_y ?? 0) || (a.map_x ?? 0) - (b.map_x ?? 0) || a.table_number - b.table_number);
    const groups = Object.groupBy ? Object.groupBy(floorTables, (table) => table.zone_code || '—') : floorTables.reduce((result, table) => { (result[table.zone_code || '—'] ||= []).push(table); return result; }, {});
    const configuredZones = gallery.data.zones?.[floor] || [];
    const floorZones = configuredZones.length ? configuredZones : Object.keys(groups).map((zone_code) => ({ zone_code, row_count: 1, column_count: 3 }));
    const info = selectionDetails(selected, tables, preferences.guest_count, preferences.together, preferences.floor_mode === 'required' ? preferences.floor : null);
    const leastWaste = options.length
        ? Math.min(...options.map((option) => option.capacity - Number(preferences.guest_count || 0)))
        : 0;
    const toggle = (table) => {
        setNotice('');
        if (selected.includes(table.table_number)) { onSelectionChange(selected.filter((number) => number !== table.table_number)); return; }
        if (busy || error || occupied.includes(table.table_number)) return;
        if (preferences.floor_mode === 'required' && preferences.floor !== null && table.floor !== preferences.floor) { setNotice('seating.required'); return; }
        if (selected.length >= 3) { setNotice('seating.max'); return; }
        if (preferences.together && selected.length && zoneKey(info.selected[0]) !== zoneKey(table)) { setNotice('seating.differentZone'); return; }
        onSelectionChange([...selected, table.table_number].sort((a, b) => a - b));
    };
    const validOption = (numbers) => !numbers.some((number) => occupied.includes(number)) && selectionDetails(numbers, tables, preferences.guest_count, preferences.together, preferences.floor_mode === 'required' ? preferences.floor : null).valid;
    const apply = (numbers, requireFreshOptions = true) => {
        if (busy || error || (requireFreshOptions && optionsKey !== key) || !validOption(numbers)) return;
        if (selected.length && selected.join(',') !== [...numbers].sort((a, b) => a - b).join(',')) setPending({ type: 'replace', numbers });
        else onSelectionChange([...numbers].sort((a, b) => a - b));
    };
    const renderAdjustments = (choices, title, requireFreshOptions) => choices.length > 0 && <div className="space-y-3">
        <h4 className="font-bold">{t(title)}</h4>
        {choices.map((choice) => <article key={choice.tables.join(',')} className="space-y-2 rounded-lg border border-gray-200 bg-white p-3">
            <SeatingSummary numbers={choice.tables} tables={tables} preferences={preferences} />
            {choice.floor_match === false && <p className="text-sm text-red-600">{t('seating.floorAlternative')}</p>}
            {choice.type_match === false && <p className="text-sm text-gray-600">{t('seating.typeAlternative')}</p>}
            <div className="flex flex-wrap gap-2">
                <button type="button" className={button} onClick={() => { setHighlight(choice.tables); setFloor(tables.find((table) => table.table_number === choice.tables[0])?.floor ?? 0); setMode('manual'); }}>{t('seating.view')}</button>
                <button type="button" className={`${button} bg-red-600 text-white`} disabled={busy || error || !validOption(choice.tables)} onClick={() => apply(choice.tables, requireFreshOptions)}>{t('seating.applyAdjustment')}</button>
            </div>
        </article>)}
    </div>;
    const tableButton = (table, schematic = false) => <button type="button" key={table.table_number} aria-pressed={selected.includes(table.table_number)} onClick={() => setPreview(table)}
        style={schematic ? { width: '100%', minHeight: 88, height: 'auto' } : { width: '100%', height: table.capacity === 10 ? 88 : table.capacity === 2 ? 64 : 48, justifySelf: 'stretch', alignSelf: 'center' }}
        className={`seating-table min-w-0 border-2 p-2 text-center text-sm ${schematic ? 'rounded-lg' : table.capacity === 10 || table.capacity === 2 ? 'rounded-2xl' : 'rounded-md'} ${selected.includes(table.table_number) ? 'border-red-600 bg-red-600 text-white' : occupied.includes(table.table_number) ? 'border-gray-400 bg-gray-200 text-gray-600' : 'border-gray-300 bg-white text-gray-800'} ${highlight.includes(table.table_number) ? 'ring-2 ring-blue-500 ring-offset-2' : ''}`}>
        <span className="block break-words font-bold leading-tight">{t('seating.table', { number: table.table_number })}</span><span className="block break-words text-xs leading-tight">{t('seating.seatCount', { count: table.capacity })}</span>
        <span className="block break-words text-xs leading-tight">{t(selected.includes(table.table_number) ? 'seating.selected' : occupied.includes(table.table_number) ? 'seating.occupied' : 'seating.available')}</span>
    </button>;

    return <section className="restaurant-gallery space-y-4">
        {!embedded && <h3 className="text-lg font-bold text-red-600">{t('seating.step2')}</h3>}
        <div className="grid min-w-0 gap-5 lg:grid-cols-[22.625rem_minmax(0,1fr)]">
        <div className="min-w-0 space-y-4 lg:self-start">
        <p className="text-sm text-gray-600">{t('seating.intro')}</p>
        <label className="block w-full text-sm font-semibold sm:max-w-[10rem]">{t('seating.guests')}<input type="number" min="1" max="40" step="1" value={preferences.guest_count} onChange={(event) => update('guest_count', event.target.value === '' ? '' : Number(event.target.value))} className={control} /></label>
        <p className="text-xs text-gray-600">{t('seating.supported')}</p>
        <div className="flex flex-wrap gap-2"><button type="button" aria-pressed={mode === 'help'} onClick={() => setMode('help')} className={`${button} ${mode === 'help' ? 'bg-red-600 text-white' : 'bg-white'}`}>{t('seating.help')}</button><button type="button" aria-pressed={mode === 'manual'} onClick={() => setMode('manual')} className={`${button} ${mode === 'manual' ? 'bg-red-600 text-white' : 'bg-white'}`}>{t('seating.manual')}</button></div>
        {mode === 'help' && <div className="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-[10rem_minmax(0,1fr)]">
                <label className="text-sm font-semibold">{t('seating.floor')}<select value={preferences.floor ?? ''} onChange={(event) => {
                    const value = event.target.value === '' ? null : Number(event.target.value);
                    onPreferencesChange({ ...preferences, floor: value, ...(value === null ? { floor_mode: 'prefer' } : {}) });
                    setNotice('');
                }} className={selectControl}><option value="">{t('seating.anyFloor')}</option>{[0, 1, 2, 3].map((value) => <option key={value} value={value}>{t(`seating.floor${value}`)}</option>)}</select></label>
                <label className="text-sm font-semibold">{t('seating.floorMode')}<select value={preferences.floor === null ? 'prefer' : preferences.floor_mode} onChange={(event) => update('floor_mode', event.target.value)} className={selectControl}><option value="prefer">{t('seating.prefer')}</option><option value="required" disabled={preferences.floor === null}>{t('seating.required')}</option></select></label>
                <label className="text-sm font-semibold">{t('seating.type')}<select value={preferences.preferred_type_id ?? ''} onChange={(event) => update('preferred_type_id', event.target.value === '' ? null : Number(event.target.value))} className={selectControl}><option value="">{t('seating.anyTypeOption')}</option>{(gallery.data.types || []).map((value) => <option key={value.id} value={value.id}>{i18n.language.startsWith('en') ? value.name_en : value.name_vi} · {t('restaurant.capacity', { count: value.capacity })}</option>)}</select></label>
                <label className="text-sm font-semibold">{t('seating.priority')}<select value={preferences.priority} onChange={(event) => update('priority', event.target.value)} className={selectControl}><option value="fit">{t('seating.fit')}</option><option value="fewest">{t('seating.fewest')}</option></select></label>
            </div>
        </div>}
        {mode && <>
            <label className="flex items-start gap-2 text-sm"><input type="checkbox" checked={!preferences.together} onChange={(event) => update('together', !event.target.checked)} className="mt-1" /><span>{t('seating.split')}<span className="block text-xs text-gray-600">{preferences.together ? t('seating.together') : t('seating.confirmSplit')}</span></span></label>
            {mode === 'help' && <button type="button" disabled={busy || !Number.isInteger(Number(preferences.guest_count)) || preferences.guest_count < 1 || preferences.guest_count > 40} onClick={() => { setShowOptions(true); setRefresh((value) => value + 1); }} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t(busy ? 'seating.finding' : error ? 'seating.retry' : 'seating.suggest')}</button>}
        </>}
        {busy && <p role="status" className="text-sm">{t('seating.finding')}</p>}
        {error && <div role="alert" className="space-y-2"><p className="text-sm text-red-600">{t('seating.error')}</p>{mode === 'manual' && <button type="button" className={button} disabled={busy} onClick={() => setRefresh((value) => value + 1)}>{t('seating.retry')}</button>}</div>}
        </div>
        <div className="min-w-0 space-y-4">
        {mode === 'help' && !showOptions && <p className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600">{t('seating.optionsHint')}</p>}
        {mode === 'help' && showOptions && !busy && !error && <div className="space-y-3">
            <h4 className="font-bold">{t('seating.options')}</h4>
            {optionsKey !== key ? <p>{t('seating.checkPreferences')}</p> : !options.length ? <p role="status">{t('seating.noOptions')}</p> : options.map((option, index) => <article key={option.tables.join(',')} className="space-y-2 rounded-xl border border-gray-200 bg-white p-3 text-sm">
                <h5 className="font-bold">{index === 0 ? t('seating.best') : t('seating.option', { number: index + 1 })}</h5>
                <p>{t('seating.capacity', { count: option.capacity, guests: preferences.guest_count })}</p>
                {option.tables.map((number) => { const table = tables.find((item) => item.table_number === number); return <p key={number}>{t('seating.table', { number })} · {t(`seating.floor${table?.floor}`)} · {t('seating.zone', { zone: table?.zone_code || '—' })} · {t('seating.seatCount', { count: table?.capacity || 0 })}</p>; })}
                <p>{t(option.nearby ? 'seating.nearby' : 'seating.apart')}</p>
                {option.type_match && option.capacity - Number(preferences.guest_count || 0) > leastWaste && <p className="rounded-md bg-gray-50 px-2 py-1 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">{t('seating.preferredTypeSecondary', { count: option.capacity - Number(preferences.guest_count || 0) })}</p>}
                {!option.floor_match && <p className="text-red-600">{t('seating.floorAlternative')}</p>}{!option.type_match && <p className="text-gray-600">{t('seating.typeAlternative')}</p>}
                <details className="rounded-lg border border-gray-200 p-3">
                    <summary className="cursor-pointer text-sm font-semibold">{t('seating.optionDetails')}</summary>
                    <div className="mt-3 space-y-4">{option.tables.map((number) => {
                        const table = tables.find((item) => item.table_number === number);
                        if (!table) return null;
                        return <div key={number} className="space-y-2">
                            <h6 className="text-sm font-bold">{t('seating.table', { number })} · {i18n.language.startsWith('en') ? table.type_name_en : table.type_name_vi}</h6>
                            <p className="text-sm text-gray-600">{localizedRestaurantText(table, 'description', i18n.language) || t('restaurant.noDetails')}</p>
                            {!table.photos?.length && table.type_photos?.length > 0 && <p className="text-xs text-gray-600">{t('seating.typePhoto', { count: table.capacity })}</p>}
                            <PhotoGallery photos={table.photos?.length ? table.photos : table.type_photos} />
                        </div>;
                    })}</div>
                </details>
                <div className="flex flex-wrap gap-2"><button type="button" onClick={() => { setHighlight(option.tables); setFloor(tables.find((table) => table.table_number === option.tables[0])?.floor ?? 0); setMode('manual'); }} className={button}>{t('seating.view')}</button><button type="button" onClick={() => apply(option.tables)} className={`${button} bg-red-600 text-white`}>{t('seating.apply')}</button></div>
            </article>)}
        </div>}
        {mode === 'manual' && <div className="space-y-3">
            <h4 className="font-bold">{t('seating.plan')}</h4><p className="text-xs text-gray-600">{t('seating.illustrativePlan')}</p>
            <div className="flex flex-wrap gap-2">{[0, 1, 2, 3].map((number) => <button type="button" key={number} aria-pressed={floor === number} onClick={() => { setFloor(number); setHighlight([]); }} className={`${button} ${floor === number ? 'bg-red-600 text-white' : 'bg-white'}`}>{t(`seating.floor${number}`)} ({tables.filter((table) => table.floor === number && !occupied.includes(table.table_number)).length})</button>)}</div>
            <p className="text-xs text-gray-600">{t('seating.changeFloor')}</p>
            {selected.length > 0 && info.selected.some((table) => table.floor !== floor) && <button type="button" onClick={() => setPending({ type: 'switch' })} className={button}>{t('seating.switchFloor')}</button>}
            <div className="flex flex-wrap gap-2">{['plan', 'list'].map((value) => <button type="button" key={value} aria-pressed={view === value} className={`${button} ${view === value ? 'bg-red-600 text-white' : 'bg-white'}`} onClick={() => setView(value)}>{t(`seating.${value}`)}</button>)}</div>
            {gallery.loading ? <p>{t('restaurant.loading')}</p> : gallery.error ? <div role="alert"><p>{t('restaurant.loadError')}</p><button type="button" onClick={gallery.reload} className={button}>{t('restaurant.retry')}</button></div> : view === 'plan' ? <div className="space-y-3 rounded-xl border border-gray-300 p-3">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1 px-1">
                    <h5 className="text-sm font-bold">{t(`seating.floor${floor}`)}</h5>
                    <span className="text-xs text-gray-600">{t(floor === 0 ? 'seating.entrance' : 'seating.staircase')}</span>
                </div>
                {floorZones.sort((a, b) => a.zone_code.localeCompare(b.zone_code)).map(({ zone_code: zone, row_count: rows, column_count: columns }) => {
                    const items = groups[zone] || [];
                    return <div key={zone} className="min-w-0 rounded-lg border border-gray-200 p-3"><h5 className="mb-2 text-sm font-semibold">{t('seating.zone', { zone })}</h5>
                        <div className="grid min-w-0 gap-3 p-1" style={{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`, gridTemplateRows: `repeat(${rows}, auto)` }}>
                            {Array.from({ length: rows * columns }, (_, index) => {
                                const x = index % columns; const y = Math.floor(index / columns);
                                const table = items.find((item) => item.map_x === x && item.map_y === y);
                                return <div key={`${zone}-${x}-${y}`} className="min-w-0" style={{ gridColumn: x + 1, gridRow: y + 1 }}>{table ? tableButton(table, true) : <div aria-hidden="true" className="min-h-[88px]" />}</div>;
                            })}
                        </div></div>;
                })}
                {!floorTables.length && <p>{t('seating.emptyFloor')}</p>}
            </div> : <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">{floorTables.map((table) => tableButton(table, true))}</div>}
        </div>}
        {notice && <p role="alert" className="text-sm text-red-600">{t(notice)}</p>}
        <SeatingSummary numbers={selected} tables={tables} preferences={preferences} />
        {review.busy && <p role="status" className="text-sm text-gray-600">{t('seating.reviewing')}</p>}
        {review.error && <div role="alert"><p className="text-sm text-red-600">{t('seating.reviewError')}</p><button type="button" className={button} onClick={review.retry}>{t('seating.retry')}</button></div>}
        {review.blocked && <p role="alert" className="text-sm font-semibold text-red-600">{t(`seating.reviewReason_${review.result.reason}`)}</p>}
        {review.result && !review.result.ai_reviewed && <p className="text-xs text-gray-600">{t('seating.reviewFallback')}</p>}
        {renderAdjustments(review.result?.alternatives || [], 'seating.reviewOptions', false)}
        {selected.length > 0 && <div className="flex flex-wrap gap-2">{selected.map((number) => <button type="button" key={number} onClick={() => onSelectionChange(selected.filter((item) => item !== number))} className={button}>{t('seating.remove')} {number}</button>)}</div>}
        <p className="text-xs text-gray-600">{t('seating.notHeld')}</p>
        {preview && <Modal isOpen title={t('seating.table', { number: preview.table_number })} onClose={() => setPreview(null)} showHeaderClose cancelText={t('restaurant.close')} className="max-w-2xl">
            <div className="restaurant-gallery space-y-3">
                <p>{t(`seating.floor${preview.floor}`)} · {t('seating.zone', { zone: preview.zone_code })} · {t('seating.seatCount', { count: preview.capacity })}</p>
                <p className="text-sm text-gray-600">{localizedRestaurantText(preview, 'area', i18n.language)} {localizedRestaurantText(preview, 'description', i18n.language) || t('restaurant.noDetails')}</p>
                {!preview.photos?.length && preview.type_photos?.length > 0 && <p className="text-sm">{t('seating.typePhoto', { count: preview.capacity })}</p>}
                <PhotoGallery photos={preview.photos?.length ? preview.photos : preview.type_photos} />
                <button type="button" disabled={!selected.includes(preview.table_number) && (busy || error || occupied.includes(preview.table_number))} onClick={() => toggle(preview)} className={`${button} bg-red-600 text-white`}>{t(selected.includes(preview.table_number) ? 'seating.remove' : occupied.includes(preview.table_number) ? 'seating.occupied' : 'seating.choose')}</button>
                {info.redundant && <p role="alert" className="text-sm text-red-600">{t('seating.redundantError')}</p>}
                {notice && <p role="alert" className="text-sm text-red-600">{t(notice)}</p>}
            </div>
        </Modal>}
        {pending && <Modal isOpen title={t(pending.type === 'switch' ? 'seating.switchConfirm' : 'seating.replace')} onClose={() => setPending(null)} onConfirm={() => { if (pending.type !== 'switch' && !validOption(pending.numbers)) return; onSelectionChange(pending.type === 'switch' ? [] : [...pending.numbers].sort((a, b) => a - b)); setPending(null); }} confirmText={t('seating.confirm')} cancelText={t('restaurant.cancel')} confirmDisabled={busy || error || (pending.type !== 'switch' && !validOption(pending.numbers))} />}
        </div>
        </div>
    </section>;
}
