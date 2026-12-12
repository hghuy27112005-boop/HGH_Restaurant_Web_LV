import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { restaurantAPI } from '../../services/api';
import { Modal } from '../../components/Shared';
import { RestaurantImage, localizedRestaurantText, useRestaurantGallery } from '../../components/RestaurantGallery';
import TableAvailabilityPanel from '../../components/TableAvailabilityPanel';
import { AdminPageShell } from '../../components/AdminUI';

const inputClass = 'mt-1 w-full min-w-0 rounded-lg border border-gray-300 bg-white p-2 text-gray-800';
const actionClass = 'rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold disabled:opacity-50';

function BilingualFields({ field, value, onChange, required = false, multiline = false }) {
    const { t } = useTranslation();
    const Tag = multiline ? 'textarea' : 'input';
    return <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        {['vi', 'en'].map((language) => <label key={language} className="block min-w-0 text-sm font-semibold">
            {t(`restaurant.${field === 'caption' ? 'caption' : field === 'area' ? 'area' : 'description'}`)} ({t(`restaurant.${language}`)})
            <Tag className={inputClass} value={value[`${field}_${language}`] || ''} onChange={(event) => onChange({ ...value, [`${field}_${language}`]: event.target.value })} required={required || Boolean(value[`${field}_${language === 'vi' ? 'en' : 'vi'}`]?.trim())} maxLength={multiline ? 2000 : 255} {...(multiline ? { rows: 3 } : { type: 'text' })} />
        </label>)}
    </div>;
}

export default function AdminRestaurantPage() {
    const { t, i18n } = useTranslation();
    const gallery = useRestaurantGallery();
    const [tab, setTab] = useState('space');
    const [search, setSearch] = useState('');
    const [photoLevel, setPhotoLevel] = useState('table');
    const [sketchFloor, setSketchFloor] = useState(0);
    const [managerOpen, setManagerOpen] = useState(false);
    const [managerFloor, setManagerFloor] = useState(0);
    const [layoutMode, setLayoutMode] = useState(false);
    const [deleteMode, setDeleteMode] = useState(false);
    const [deleteSelection, setDeleteSelection] = useState([]);
    const [draggedTable, setDraggedTable] = useState(null);
    const [floorFilter, setFloorFilter] = useState('');
    const [tableCapacityFilter, setTableCapacityFilter] = useState('');
    const [tableNumber, setTableNumber] = useState(null);
    const [tableForm, setTableForm] = useState(null);
    const [newTableForm, setNewTableForm] = useState(null);
    const [newTableError, setNewTableError] = useState('');
    const [typeForm, setTypeForm] = useState(null);
    const [deletingType, setDeletingType] = useState(null);
    const [photoForm, setPhotoForm] = useState(null);
    const [file, setFile] = useState(null);
    const [filePreview, setFilePreview] = useState('');
    useEffect(() => {
        if (!file) { setFilePreview(''); return; }
        const url = URL.createObjectURL(file);
        setFilePreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);
    useEffect(() => {
        if (!managerOpen) return undefined;
        gallery.reload();
        const refresh = () => gallery.reload();
        const timer = window.setInterval(refresh, 15000);
        window.addEventListener('focus', refresh);
        return () => { window.clearInterval(timer); window.removeEventListener('focus', refresh); };
    }, [managerOpen]);
    useEffect(() => {
        if (!deleteSelection.length) return;
        const lockedNumbers = new Set(gallery.data.tables.filter((item) => item.has_unfinished_booking).map((item) => item.table_number));
        setDeleteSelection((selected) => selected.filter((number) => !lockedNumbers.has(number)));
    }, [gallery.data.tables]);
    const [deleting, setDeleting] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const table = gallery.data.tables.find((item) => item.table_number === tableNumber);
    const photos = tab === 'space' ? gallery.data.photos : table?.photos || [];
    const normalizeSearch = (value) => String(value || '').toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd').trim();
    const matchingTables = gallery.data.tables.filter((item) => {
        const haystack = normalizeSearch([
            item.table_number,
            item.area_vi,
            item.area_en,
            item.zone_code && `khu ${item.zone_code}`,
            item.zone_code,
            item.capacity,
            t(`seating.floor${item.floor}`),
        ].filter(Boolean).join(' '));
        return haystack.includes(normalizeSearch(search))
            && (floorFilter === '' || item.floor === Number(floorFilter))
            && (tableCapacityFilter === '' || item.table_type_id === Number(tableCapacityFilter));
    });
    const clearNotice = () => setError('');
    const floorZones = (floor) => {
        const configured = gallery.data.zones?.[floor] || [];
        if (configured.length) return configured;
        return [...new Set(gallery.data.tables.filter((item) => item.floor === floor).map((item) => item.zone_code || 'A'))].sort().map((zone_code) => ({ zone_code, row_count: 1, column_count: 3 }));
    };
    const managerDiagram = (floor) => <div className="space-y-3 rounded-lg border border-gray-300 p-3">
        <div className="flex flex-wrap items-center gap-3"><h3 className="font-bold">{t(`seating.floor${floor}`)}</h3><span className="text-sm text-gray-500">{t(floor === 0 ? 'seating.entrance' : 'seating.staircase')}</span></div>
        <div className="table-legend !my-0"><span><i className="table-dot available" />{t('restaurant.adminTableAvailable')}</span><span><i className="table-dot occupied" />{t('restaurant.hasUnfinishedBooking')}</span></div>
        <div className="grid grid-cols-1 gap-3 xl:grid-cols-2">{floorZones(floor).map(({ zone_code: zone, row_count: rows, column_count: columns }) => {
            const zoneTables = gallery.data.tables.filter((item) => item.floor === floor && (item.zone_code || 'A') === zone);
            return <section key={zone} className="min-w-0 rounded-lg border border-dashed border-gray-300 p-2"><h4 className="mb-2 font-semibold">{t('seating.zone', { zone })}</h4>
                <div className="overflow-x-auto"><div className="grid min-w-0 gap-2" style={{ width: `max(100%, ${columns * 72}px)`, gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`, gridTemplateRows: `repeat(${rows}, minmax(64px, auto))` }}>
                    {Array.from({ length: rows * columns }, (_, index) => {
                        const x = index % columns; const y = Math.floor(index / columns);
                        const item = zoneTables.find((table) => table.map_x === x && table.map_y === y);
                        const selected = item && deleteSelection.includes(item.table_number);
                        const positionLocked = Boolean(item?.has_unfinished_booking);
                        return <div key={`${zone}-${x}-${y}`} onDragOver={(event) => layoutMode && draggedTable && !draggedTable.has_unfinished_booking && event.preventDefault()} onDrop={(event) => {
                            event.preventDefault();
                            if (!layoutMode || !draggedTable || draggedTable.has_unfinished_booking || item) return;
                            run(() => restaurantAPI.updateTable(draggedTable.table_number, { floor, zone_code: zone, map_x: x, map_y: y }), () => setDraggedTable(null));
                        }} className={`flex min-h-16 items-center justify-center rounded-md border border-dashed ${item ? 'border-transparent bg-transparent' : 'border-gray-300 bg-gray-50'} ${layoutMode && !item ? 'text-xs text-gray-400' : ''}`}>
                            {item ? <button type="button" disabled={deleteMode && positionLocked} aria-label={positionLocked ? t('restaurant.hasUnfinishedBooking') : t('restaurant.table', { number: item.table_number })} title={positionLocked ? t('restaurant.hasUnfinishedBooking') : undefined} draggable={layoutMode && !positionLocked} onDragStart={() => !positionLocked && setDraggedTable(item)} onDragEnd={() => setDraggedTable(null)} onClick={() => deleteMode && !positionLocked && setDeleteSelection((current) => current.includes(item.table_number) ? current.filter((number) => number !== item.table_number) : [...current, item.table_number])} className={`flex h-full min-h-16 w-full flex-col items-center justify-center px-1 py-2 text-center text-sm ${selected ? 'bg-red-200 ring-2 ring-red-600' : ''} ${layoutMode && !positionLocked ? 'cursor-grab active:cursor-grabbing' : ''} ${positionLocked ? 'cursor-not-allowed' : ''}`}>
                                <span style={{ width: item.capacity === 5 ? '50%' : item.capacity === 2 ? '68%' : item.capacity === 10 ? '88%' : '100%', minWidth: 56, minHeight: item.capacity === 10 ? 78 : item.capacity === 2 ? 56 : 46 }} className={`flex flex-col items-center justify-center rounded border border-dashed px-1 text-xs ${positionLocked ? 'admin-table-booked' : 'admin-table-free'} ${[2, 10].includes(item.capacity) ? 'rounded-2xl' : 'rounded-md'}`}><span className="whitespace-nowrap font-semibold">{t('restaurant.table', { number: item.table_number })}</span><span className="whitespace-nowrap text-gray-600">{t('seating.seatCount', { count: item.capacity })}</span>{deleteMode && selected && <span className="max-w-full text-center text-[10px] leading-tight text-red-700">{t('restaurant.selectedForDelete')}</span>}</span>
                            </button> : layoutMode ? <span aria-label={t('restaurant.emptySlot')} title={t('restaurant.emptySlot')} className="text-gray-400">·</span> : null}
                        </div>;
                    })}
                </div></div>
                {layoutMode && <div className="mt-2 flex flex-wrap gap-2"><button type="button" disabled={busy || rows >= 10} onClick={() => run(() => restaurantAPI.updateZone(floor, zone, { row_count: rows + 1 }))} className={actionClass}>{t('restaurant.addRow')}</button><button type="button" disabled={busy || columns >= 10} onClick={() => run(() => restaurantAPI.updateZone(floor, zone, { column_count: columns + 1 }))} className={actionClass}>{t('restaurant.addColumn')}</button>
                    {Array.from({ length: rows }, (_, row) => !zoneTables.some((table) => table.map_y === row) && <button key={`r${row}`} type="button" disabled={busy || rows <= 1 || zoneTables.some((table) => table.map_y > row && table.has_unfinished_booking)} onClick={() => run(() => restaurantAPI.updateZone(floor, zone, { remove_row: row }))} className={`${actionClass} text-red-600`}>{t('restaurant.removeRow', { number: row + 1 })}</button>)}
                    {Array.from({ length: columns }, (_, col) => !zoneTables.some((table) => table.map_x === col) && <button key={`c${col}`} type="button" disabled={busy || columns <= 1 || zoneTables.some((table) => table.map_x > col && table.has_unfinished_booking)} onClick={() => run(() => restaurantAPI.updateZone(floor, zone, { remove_column: col }))} className={`${actionClass} text-red-600`}>{t('restaurant.removeColumn', { number: col + 1 })}</button>)}
                </div>}
            </section>;
        })}</div>
    </div>;
    const run = async (operation, close, reportError = setError) => {
        setBusy(true);
        clearNotice();
        try {
            await operation();
            close?.();
            gallery.reload();
        } catch (exception) {
            const validation = Object.values(exception?.response?.data?.errors || {}).flat()[0];
            reportError(validation || 'restaurant.error');
        } finally {
            setBusy(false);
        }
    };
    const openPhoto = (photo, fallbackPhoto = null) => {
        clearNotice();
        setFile(null);
        setPhotoForm(photo || { caption_vi: fallbackPhoto?.caption_vi || '', caption_en: fallbackPhoto?.caption_en || '', sort_order: Math.min(9999, photos.reduce((max, item) => Math.max(max, item.sort_order), -1) + 1), table_number: tab === 'tables' && photoLevel === 'table' ? tableNumber : null, table_capacity: tab === 'tables' && photoLevel === 'type' ? capacity : null, fallbackPhoto });
    };
    const savePhoto = (event) => {
        event.preventDefault();
        if ((!photoForm.id && !file) || (file && (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024))) {
            setError('restaurant.invalidFile');
            return;
        }
        run(() => {
            const form = new FormData();
            if (file) form.append('image', file);
            for (const key of ['caption_vi', 'caption_en', 'sort_order', ...(!photoForm.id ? ['table_number', 'table_capacity'] : [])]) {
                const value = photoForm[key];
                if (value != null) form.append(key, value);
            }
            return photoForm.id ? restaurantAPI.updatePhoto(photoForm.id, form) : restaurantAPI.upload(form);
        }, () => { setPhotoForm(null); setFile(null); });
    };
    const saveType = (event) => {
        event.preventDefault();
        if (!typeForm.id && !file) { setError('restaurant.invalidFile'); return; }
        if (file && (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024)) { setError('restaurant.invalidFile'); return; }
        run(() => {
            const form = new FormData();
            for (const key of ['table_type_name', 'table_type_name_en', 'capacity', 'caption_vi', 'caption_en']) form.append(key, typeForm[key]);
            if (file) form.append('image', file);
            return typeForm.id ? restaurantAPI.updateType(typeForm.id, form) : restaurantAPI.createType(form);
        }, () => { setTypeForm(null); setFile(null); });
    };
    const renderPhotos = () => <div>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h3 className="font-bold">{t('restaurant.photos')}</h3>
            <button type="button" onClick={() => openPhoto(null)} disabled={busy || gallery.loading || gallery.error} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t('restaurant.upload')}</button>
        </div>
        <p className="mb-3 text-sm text-gray-600">{tab === 'space' && <>{t('restaurant.orderHint')} </>}{t('restaurant.replaceHint')}</p>
        {!photos.length ? <RestaurantImage className="min-h-32" /> : <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {photos.map((photo) => <article key={photo.id} className="min-w-0 overflow-hidden rounded-xl border border-gray-200 bg-white">
                <RestaurantImage photo={photo} className="h-44" />
                <div className="space-y-2 p-3">
                    <p className="break-words font-semibold">{localizedRestaurantText(photo, 'caption', i18n.language)}</p>
                    <p className="text-sm text-gray-600">{t('restaurant.order')}: {photo.sort_order}</p>
                    {photo.is_illustration && <p className="text-sm text-gray-600">{t('restaurant.illustration')}</p>}
                    <div className="flex flex-wrap gap-2">
                        <button type="button" onClick={() => openPhoto(photo)} disabled={busy} className={actionClass}>{t('restaurant.editPhoto')}</button>
                        <button type="button" onClick={() => { clearNotice(); setDeleting(photo); }} disabled={busy} className={`${actionClass} text-red-600`}>{t('restaurant.delete')}</button>
                    </div>
                </div>
            </article>)}
        </div>}
    </div>;

    return <AdminPageShell title={t('restaurant.title')}>
        <main className="restaurant-gallery mx-auto w-full p-3 text-gray-800 sm:p-6">
        <div className="my-5 flex flex-wrap gap-2" role="group" aria-label={t('restaurant.title')}>
            {['space', 'tables'].map((value) => <button type="button" key={value} aria-pressed={tab === value} onClick={() => { setTab(value); setTableNumber(null); clearNotice(); }} className={`rounded-lg border px-4 py-2 font-semibold ${tab === value ? 'border-red-600 bg-red-600 text-white' : 'border-gray-300 bg-white'}`}>{t(`restaurant.${value}`)}</button>)}
        </div>
        {error && !photoForm && !tableForm && !newTableForm && !typeForm && !deleting && !deletingType && <p role="alert" className="mb-4 text-red-600">{t(error, { defaultValue: error })}</p>}
        {gallery.loading ? <p role="status">{t('restaurant.loading')}</p> : gallery.error ? <div role="alert"><p>{t('restaurant.loadError')}</p><button type="button" onClick={gallery.reload} className={`${actionClass} mt-3`}>{t('restaurant.retry')}</button></div> : tab === 'space' ? renderPhotos() : <>
            <div className="mb-4 flex flex-wrap gap-2">{['table', 'type', 'availability'].map((level) => <button type="button" key={level} aria-pressed={photoLevel === level} onClick={() => { setPhotoLevel(level); clearNotice(); }} className={`${actionClass} ${photoLevel === level ? 'bg-red-600 text-white' : 'bg-white'}`}>{t(level === 'table' ? 'restaurant.tables' : level === 'type' ? 'restaurant.tableTypes' : 'restaurant.availability')}</button>)}</div>
            {photoLevel === 'table' && <section className="mb-4 rounded-xl border border-dashed border-gray-400 bg-white p-4">
                <div className="mb-1 flex flex-wrap items-center justify-between gap-3"><h2 className="font-bold">{t('seating.adminSketchTitle')}</h2><button type="button" onClick={() => { setManagerOpen(true); setManagerFloor(0); setLayoutMode(false); setDeleteMode(false); setDeleteSelection([]); }} className="rounded-lg border border-gray-300 bg-white px-4 py-2 font-semibold">{t('restaurant.manageTables')}</button></div>
                <p className="mb-3 text-sm text-gray-600">{t('seating.adminSketchHelp')}</p>
                {<>
                        {managerDiagram(sketchFloor)}
                        <div className="mt-3 flex items-center justify-center gap-4">
                            <button type="button" aria-label={t('seating.previousFloor')} onClick={() => setSketchFloor((current) => (current + 3) % 4)} className={`${actionClass} px-4 text-xl leading-none`}>
                                <span aria-hidden="true">←</span>
                            </button>
                            <span className="min-w-14 text-center text-sm font-semibold" aria-live="polite">{sketchFloor + 1} / 4</span>
                            <button type="button" aria-label={t('seating.nextFloor')} onClick={() => setSketchFloor((current) => (current + 1) % 4)} className={`${actionClass} px-4 text-xl leading-none`}>
                                <span aria-hidden="true">→</span>
                            </button>
                        </div>
                    </>}
                <p className="mt-3 text-xs text-gray-600">{t('seating.adminSketchLegend')}</p>
            </section>}
            {photoLevel === 'type' ? <section className="space-y-4 rounded-xl border border-gray-200 bg-white p-4">
                <div className="flex flex-wrap items-center justify-between gap-3"><h2 className="font-bold">{t('restaurant.tableTypes')}</h2><button type="button" disabled={busy} onClick={() => { clearNotice(); setFile(null); setTypeForm({ table_type_name: '', table_type_name_en: '', capacity: '', caption_vi: '', caption_en: '' }); }} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t('restaurant.addType')}</button></div>
                {!gallery.data.types?.length ? <RestaurantImage className="min-h-32" /> : <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">{gallery.data.types.map((item) => <article key={item.id} className="overflow-hidden rounded-xl border border-gray-200 bg-white">
                    <RestaurantImage photo={item.photo} className="h-44" />
                    <div className="space-y-2 p-3"><p className="font-semibold">{i18n.language.startsWith('en') ? item.name_en : item.name_vi}</p><p className="text-sm text-gray-600">{t('restaurant.capacity', { count: item.capacity })} · {t('restaurant.assignedTables', { count: item.table_count })}</p>{item.photo && <><p>{localizedRestaurantText(item.photo, 'caption', i18n.language)}</p>{item.photo.is_illustration && <p className="text-sm text-gray-600">{t('restaurant.illustration')}</p>}</>}
                        <div className="flex flex-wrap gap-2"><button type="button" disabled={busy} onClick={() => { clearNotice(); setFile(null); setTypeForm({ id: item.id, table_type_name: item.name_vi, table_type_name_en: item.name_en, capacity: item.capacity, caption_vi: item.photo?.caption_vi || '', caption_en: item.photo?.caption_en || '', photo: item.photo }); }} className={actionClass}>{t('restaurant.editType')}</button><button type="button" disabled={busy} onClick={() => { clearNotice(); setDeletingType(item); }} className={`${actionClass} text-red-600`}>{t('restaurant.deleteType')}</button></div>
                    </div>
                </article>)}</div>}
                </section> : photoLevel === 'availability' ? <TableAvailabilityPanel gallery={gallery} /> : <>
            <div className="mb-3 flex flex-wrap items-end gap-4">
                <label className="flex flex-col gap-2 text-sm font-semibold">{t('seating.adminTypeFilter')}<select value={tableCapacityFilter} onChange={(event) => setTableCapacityFilter(event.target.value)} className={`${inputClass} mt-0 sm:w-64`}><option value="">{t('seating.adminAnyType')}</option>{(gallery.data.types || []).map((value) => <option key={value.id} value={value.id}>{i18n.language.startsWith('en') ? value.name_en : value.name_vi} · {t('restaurant.capacity', { count: value.capacity })}</option>)}</select></label>
                <label className="flex flex-col gap-2 text-sm font-semibold">{t('seating.adminFloorFilter')}<select value={floorFilter} onChange={(event) => setFloorFilter(event.target.value)} className={`${inputClass} mt-0 sm:w-48`}><option value="">{t('seating.adminAnyFloor')}</option>{[0, 1, 2, 3].map((value) => <option key={value} value={value}>{t(`seating.floor${value}`)}</option>)}</select></label>
            </div>
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <label htmlFor="admin-table-search" className="whitespace-nowrap text-sm font-semibold">{t('restaurant.search')}</label>
                <input id="admin-table-search" type="search" className={`${inputClass} mt-0 w-full sm:max-w-lg sm:flex-1`} value={search} onChange={(event) => setSearch(event.target.value)} />
            </div>
            {!matchingTables.length && <p role="status">{t('restaurant.noTables')}</p>}
            <div className="grid max-h-96 grid-cols-1 gap-3 overflow-y-auto p-1 sm:grid-cols-2 lg:grid-cols-3">
                {matchingTables.map((item) => <button type="button" key={item.table_number} onClick={() => { setTableNumber(item.table_number); clearNotice(); }} aria-pressed={tableNumber === item.table_number} className={`flex min-w-0 items-center gap-3 rounded-xl border p-3 text-left ${item.has_unfinished_booking ? 'admin-table-locked-card' : 'bg-white'} ${tableNumber === item.table_number ? 'border-red-600 ring-1 ring-red-600' : 'border-gray-200'}`}>
                    <div className="w-20 shrink-0"><RestaurantImage photo={item.photos[0] || item.type_photos?.[0]} className="h-16 rounded-lg text-xs" /></div>
                    <div className="min-w-0"><h2 className="font-bold">{t('restaurant.table', { number: item.table_number })}</h2><p className="text-sm text-gray-600">{i18n.language.startsWith('en') ? item.type_name_en : item.type_name_vi} · {t('restaurant.capacity', { count: item.capacity })} · {item.floor == null ? t('seating.unconfigured') : t(`seating.floor${item.floor}`)} · {t('seating.zone', { zone: item.zone_code || '—' })}</p><p className="break-words text-sm text-gray-600">{localizedRestaurantText(item, 'area', i18n.language)}</p>{item.has_unfinished_booking && <p className="mt-1 text-sm font-semibold text-amber-800 dark:text-amber-200">{t('restaurant.hasUnfinishedBooking')}</p>}</div>
                </button>)}
            </div>
            {table && <section className="mt-6 rounded-xl border border-gray-200 bg-white p-4 sm:p-5">
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 className="text-lg font-bold">{t('restaurant.table', { number: tableNumber })}</h2><button type="button" className={actionClass} onClick={() => { clearNotice(); setTableForm({ table_type_id: table.table_type_id, area_vi: table.area_vi || '', area_en: table.area_en || '', description_vi: table.description_vi || '', description_en: table.description_en || '', floor: table.floor ?? 0, zone_code: table.zone_code || '', map_x: table.map_x ?? 0, map_y: table.map_y ?? 0 }); }}>{t('restaurant.editInfo')}</button></div>
                <p className="mb-2 break-words text-sm">{localizedRestaurantText(table, 'area', i18n.language)}</p>
                <p className="mb-4 break-words text-sm text-gray-600">{localizedRestaurantText(table, 'description', i18n.language) || t('restaurant.noDetails')}</p>
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><h3 className="font-bold">{t('restaurant.photos')}</h3><button type="button" onClick={() => openPhoto(table.photos[0] || null, table.type_photos?.[0] || null)} disabled={busy || gallery.loading || gallery.error} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t('restaurant.editPhotos')}</button></div>
                <p className="mb-3 text-sm text-gray-600">{t('restaurant.typePhotoApplied', { count: table.capacity })}</p>
                <div className="max-w-xl"><RestaurantImage photo={table.photos[0] || table.type_photos?.[0]} className="h-56 rounded-lg" /></div>
            </section>}
            </>}
        </>}
        {managerOpen && <Modal isOpen title={t('restaurant.manageTables')} onClose={() => { if (!busy) { setManagerOpen(false); setLayoutMode(false); setDeleteMode(false); setDeleteSelection([]); } }} showHeaderClose showFooterClose={false} className="max-w-6xl">
            <div className="restaurant-gallery space-y-4">
                <div className="flex flex-wrap items-end gap-3"><label className="min-w-48 flex-1 text-sm font-semibold">{t('seating.floor')}<select value={managerFloor} onChange={(event) => { setManagerFloor(Number(event.target.value)); setDeleteSelection([]); }} className={inputClass}>{[0, 1, 2, 3].map((value) => <option key={value} value={value}>{t(`seating.floor${value}`)}</option>)}</select></label><button type="button" disabled={busy || !gallery.data.types?.length} onClick={() => { clearNotice(); setNewTableError(''); const zones = floorZones(managerFloor); setNewTableForm({ table_type_id: gallery.data.types[0]?.id || '', floor: managerFloor, zone_code: zones[0]?.zone_code || 'A' }); }} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t('restaurant.addTable')}</button></div>
                {managerDiagram(managerFloor)}
                {layoutMode && <p className="text-sm text-gray-600">{t('restaurant.dragInstruction')}</p>}
                <div className="flex flex-wrap gap-2"><button type="button" disabled={busy || deleteMode} onClick={() => { setLayoutMode((value) => !value); setDraggedTable(null); }} className={`${actionClass} ${layoutMode ? 'bg-red-600 text-white' : 'bg-white'}`}>{t(layoutMode ? 'restaurant.finishEditing' : 'restaurant.editLayout')}</button><button type="button" disabled={busy || layoutMode || (deleteMode && !deleteSelection.length)} onClick={() => {
                    if (!deleteMode) { setDeleteMode(true); setDeleteSelection([]); return; }
                    const selectedNumbers = [...deleteSelection];
                    run(() => restaurantAPI.deactivateTables(selectedNumbers), () => { setDeleteMode(false); setDeleteSelection([]); if (tableNumber && selectedNumbers.includes(tableNumber)) setTableNumber(null); });
                }} className={`${actionClass} ${deleteMode ? 'bg-red-600 text-white' : 'bg-white'}`}>{t(deleteMode ? 'restaurant.confirmDeleteTables' : 'restaurant.deleteTables')}</button>{deleteMode && <button type="button" disabled={busy} onClick={() => { setDeleteMode(false); setDeleteSelection([]); }} className={actionClass}>{t('restaurant.cancel')}</button>}</div>
                {deleteMode && <p className="text-sm text-gray-600">{t('restaurant.deleteTablesHelp')}</p>}
                {error && <p role="alert" className="text-red-600">{t(error, { defaultValue: error })}</p>}
            </div>
        </Modal>}
        {typeForm && <Modal isOpen title={t(typeForm.id ? 'restaurant.editType' : 'restaurant.addType')} onClose={() => { if (!busy) { setTypeForm(null); setFile(null); } }} showHeaderClose showFooterClose={false} className="max-w-2xl">
            <form onSubmit={saveType} className="restaurant-gallery space-y-4"><fieldset disabled={busy} className="space-y-4">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2"><label className="text-sm font-semibold">{t('restaurant.typeName')} ({t('restaurant.vi')})<input required maxLength="50" value={typeForm.table_type_name} onChange={(event) => setTypeForm({ ...typeForm, table_type_name: event.target.value })} className={inputClass} /></label><label className="text-sm font-semibold">{t('restaurant.typeName')} ({t('restaurant.en')})<input required maxLength="50" value={typeForm.table_type_name_en} onChange={(event) => setTypeForm({ ...typeForm, table_type_name_en: event.target.value })} className={inputClass} /></label></div>
                <label className="block text-sm font-semibold">{t('restaurant.capacityInput')}<input required type="number" min="1" max="500" step="1" value={typeForm.capacity} onChange={(event) => setTypeForm({ ...typeForm, capacity: event.target.value })} className={inputClass} /></label>
                <label className="block text-sm font-semibold">{t(typeForm.id ? 'restaurant.replaceImage' : 'restaurant.image')}<input type="file" accept="image/jpeg,image/png,image/webp" required={!typeForm.id} onChange={(event) => { const next = event.target.files?.[0] || null; if (next && (!['image/jpeg', 'image/png', 'image/webp'].includes(next.type) || next.size > 5 * 1024 * 1024)) { setError('restaurant.invalidFile'); setFile(null); event.target.value = ''; return; } setError(''); setFile(next); }} className={inputClass} /></label>
                {(filePreview || typeForm.photo) && <RestaurantImage photo={filePreview ? { ...typeForm.photo, url: filePreview } : typeForm.photo} className="max-h-56 rounded-lg object-contain" />}
                <BilingualFields field="caption" value={typeForm} onChange={setTypeForm} required />
                {error && <p role="alert" className="text-red-600">{t(error, { defaultValue: error })}</p>}
                <div className="flex flex-wrap justify-end gap-2"><button type="button" disabled={busy} onClick={() => { setTypeForm(null); setFile(null); }} className={actionClass}>{t('restaurant.cancel')}</button><button type="submit" disabled={busy} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t(busy ? 'restaurant.busy' : 'restaurant.save')}</button></div>
            </fieldset></form>
        </Modal>}
        {newTableForm && <Modal isOpen title={t('restaurant.addTable')} onClose={() => { if (!busy) { setNewTableForm(null); setNewTableError(''); } }} showHeaderClose showFooterClose={false} className="max-w-xl">
            <form className="restaurant-gallery space-y-4" onSubmit={(event) => { event.preventDefault(); setNewTableError(''); run(async () => { const response = await restaurantAPI.createTable(newTableForm); setTableNumber(response.data.table_number); setSearch(''); return response; }, () => { setNewTableForm(null); setNewTableError(''); }, setNewTableError); }}><fieldset disabled={busy} className="space-y-4">
                <label className="block text-sm font-semibold">{t('seating.type')}<select required value={newTableForm.table_type_id} onChange={(event) => setNewTableForm({ ...newTableForm, table_type_id: Number(event.target.value) })} className={inputClass}>{(gallery.data.types || []).map((value) => <option key={value.id} value={value.id}>{i18n.language.startsWith('en') ? value.name_en : value.name_vi} · {t('restaurant.capacity', { count: value.capacity })}</option>)}</select></label>
                <label className="block text-sm font-semibold">{t('seating.floor')}<select value={newTableForm.floor} onChange={(event) => setNewTableForm({ ...newTableForm, floor: Number(event.target.value) })} className={inputClass}>{[0, 1, 2, 3].map((value) => <option key={value} value={value}>{t(`seating.floor${value}`)}</option>)}</select></label>
                <label className="block text-sm font-semibold">{t('seating.zoneCode')}<input required maxLength="20" pattern="[A-Z0-9-]{1,20}" value={newTableForm.zone_code} onChange={(event) => setNewTableForm({ ...newTableForm, zone_code: event.target.value.toUpperCase() })} className={inputClass} /></label>
                <p className="text-sm text-gray-600">{t('restaurant.tableNumberAuto')}</p>{newTableError && <p role="alert" className="text-red-600">{t(newTableError, { defaultValue: newTableError })}</p>}
                <div className="flex justify-end gap-2"><button type="button" disabled={busy} onClick={() => setNewTableForm(null)} className={actionClass}>{t('restaurant.cancel')}</button><button type="submit" disabled={busy} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white">{t(busy ? 'restaurant.busy' : 'restaurant.addTable')}</button></div>
            </fieldset></form>
        </Modal>}
        {photoForm && <Modal isOpen title={t(photoForm.id ? 'restaurant.editPhoto' : 'restaurant.editPhotos')} onClose={() => { if (!busy) setPhotoForm(null); }} showHeaderClose showFooterClose={false} className="max-w-2xl">
            <form onSubmit={savePhoto} className="restaurant-gallery space-y-4">
                <fieldset disabled={busy} className="min-w-0 space-y-4">
                <label className="block text-sm font-semibold">{t(photoForm.id ? 'restaurant.replaceImage' : 'restaurant.image')}<input type="file" accept="image/jpeg,image/png,image/webp" required={!photoForm.id} onChange={(event) => {
                    const next = event.target.files?.[0] || null;
                    if (next && (!['image/jpeg', 'image/png', 'image/webp'].includes(next.type) || next.size > 5 * 1024 * 1024)) {
                        setError('restaurant.invalidFile'); setFile(null); event.target.value = ''; return;
                    }
                    setError(''); setFile(next);
                }} className={inputClass} /></label>
                {photoForm.id && <p className="text-sm text-gray-600">{t('restaurant.replaceImageHelp')}</p>}
                {(filePreview || photoForm.id || photoForm.fallbackPhoto) && <RestaurantImage photo={filePreview ? { ...photoForm, url: filePreview } : photoForm.id ? photoForm : photoForm.fallbackPhoto} className="max-h-56 rounded-lg object-contain" />}
                {photoForm.fallbackPhoto && !photoForm.id && <p className="text-sm text-gray-600">{t('restaurant.editIllustrationHint')}</p>}
                <BilingualFields field="caption" value={photoForm} onChange={setPhotoForm} required />
                <label className="block text-sm font-semibold">{t('restaurant.order')}<input type="number" required min="0" max="9999" step="1" value={photoForm.sort_order} onChange={(event) => setPhotoForm({ ...photoForm, sort_order: event.target.value })} className={inputClass} /></label>
                {error && <p role="alert" className="text-red-600">{t(error, { defaultValue: error })}</p>}
                <div className="flex flex-wrap justify-end gap-2"><button type="button" disabled={busy} onClick={() => setPhotoForm(null)} className={actionClass}>{t('restaurant.cancel')}</button><button type="submit" disabled={busy} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t(busy ? 'restaurant.busy' : 'restaurant.save')}</button></div>
                </fieldset>
            </form>
        </Modal>}
        {tableForm && <Modal isOpen title={t('restaurant.table', { number: tableNumber })} onClose={() => { if (!busy) setTableForm(null); }} showHeaderClose showFooterClose={false} className="max-w-2xl">
            <form className="restaurant-gallery space-y-4" onSubmit={(event) => { event.preventDefault(); run(() => restaurantAPI.updateTable(tableNumber, tableForm), () => setTableForm(null)); }}>
                <p className="text-sm text-gray-600">{t('restaurant.requiredBoth')}</p>
                <p className="text-sm text-gray-600">{t('seating.layoutHelp')}</p>
                {table?.has_unfinished_booking && <p className="rounded border border-amber-400 bg-amber-100 p-2 text-sm font-semibold text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">{t('restaurant.hasUnfinishedBooking')}</p>}
                <label className="block text-sm font-semibold">{t('seating.type')}<select value={tableForm.table_type_id} onChange={(event) => setTableForm({ ...tableForm, table_type_id: Number(event.target.value) })} className={inputClass}>{(gallery.data.types || []).map((value) => <option key={value.id} value={value.id}>{i18n.language.startsWith('en') ? value.name_en : value.name_vi} · {t('restaurant.capacity', { count: value.capacity })}</option>)}</select></label>
                <label className="block text-sm font-semibold">{t('seating.floor')}<select disabled={table?.has_unfinished_booking} value={tableForm.floor} onChange={(event) => setTableForm({ ...tableForm, floor: Number(event.target.value) })} className={inputClass}>{[0, 1, 2, 3].map((value) => <option key={value} value={value}>{t(`seating.floor${value}`)}</option>)}</select></label>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">{['zone_code', 'map_x', 'map_y'].map((field) => <label key={field} className="block text-sm font-semibold">{t(`seating.${{zone_code:'zoneCode',map_x:'mapX',map_y:'mapY'}[field]}`)}<input disabled={table?.has_unfinished_booking} required type={field.startsWith('map_') ? 'number' : 'text'} min="0" max="9" step="1" maxLength="20" pattern={field.startsWith('map_') ? undefined : '[A-Z0-9-]{1,20}'} value={tableForm[field]} onChange={(event) => setTableForm({ ...tableForm, [field]: field.startsWith('map_') ? event.target.value : event.target.value.toUpperCase() })} className={inputClass} /></label>)}</div>
                <BilingualFields field="area" value={tableForm} onChange={setTableForm} />
                <BilingualFields field="description" value={tableForm} onChange={setTableForm} multiline />
                {error && <p role="alert" className="text-red-600">{t(error)}</p>}
                <div className="flex flex-wrap justify-end gap-2"><button type="button" disabled={busy} onClick={() => setTableForm(null)} className={actionClass}>{t('restaurant.cancel')}</button><button type="submit" disabled={busy} className="rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{t(busy ? 'restaurant.busy' : 'restaurant.save')}</button></div>
            </form>
        </Modal>}
        {deleting && <Modal isOpen title={t('restaurant.deleteConfirm')} onClose={() => { if (!busy) setDeleting(null); }} onConfirm={() => run(() => restaurantAPI.deletePhoto(deleting.id), () => setDeleting(null))} confirmText={t('restaurant.delete')} cancelText={t('restaurant.cancel')} confirmDisabled={busy}>
            <RestaurantImage photo={deleting} className="h-40 rounded-lg" />
            {error && <p role="alert" className="text-red-600">{t(error, { defaultValue: error })}</p>}
        </Modal>}
        {deletingType && <Modal isOpen title={t('restaurant.deleteTypeConfirm', { name: i18n.language.startsWith('en') ? deletingType.name_en : deletingType.name_vi })} onClose={() => { if (!busy) setDeletingType(null); }} onConfirm={() => run(() => restaurantAPI.deleteType(deletingType.id), () => setDeletingType(null))} confirmText={t('restaurant.deleteType')} cancelText={t('restaurant.cancel')} confirmDisabled={busy}>
            {deletingType.photo && <RestaurantImage photo={deletingType.photo} className="h-40 rounded-lg" />}{error && <p role="alert" className="text-red-600">{t(error, { defaultValue: error })}</p>}
        </Modal>}
        </main>
    </AdminPageShell>;
}
