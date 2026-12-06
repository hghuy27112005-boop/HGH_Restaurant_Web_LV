import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { promotionAPI, publicTableAvailabilityAPI, restaurantAPI, serverTimeAPI } from '../../services/api';

const pad = (value) => String(value).padStart(2, '0');
const dateKey = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
const parseDate = (value) => new Date(String(value).includes('T') ? value : String(value).replace(' ', 'T'));
const STATUS_ORDER = { ongoing: 0, upcoming: 1, ended: 2 };

function getStatus(event, now) {
    const start = parseDate(event.start_time);
    const end = parseDate(event.end_time);
    if (start <= now && end >= now) return 'ongoing';
    return start > now ? 'upcoming' : 'ended';
}

function Section({ title, icon, open, onToggle, children }) {
    return (
        <section className="updates-section">
            <button type="button" className="updates-section-toggle" aria-expanded={open} onClick={onToggle}>
                <span className="updates-section-title"><i className={`fas ${icon}`} aria-hidden="true" />{title}</span>
                <i className={`fas fa-chevron-${open ? 'up' : 'down'} updates-chevron`} aria-hidden="true" />
            </button>
            {open && <div className="updates-section-content">{children}</div>}
        </section>
    );
}

export default function CustomerUpdatesPage() {
    const { t, i18n } = useTranslation();
    const [openSections, setOpenSections] = useState({ tables: true, events: true });
    const [gallery, setGallery] = useState(null);
    const [events, setEvents] = useState([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [serverOffset, setServerOffset] = useState(0);
    const [clock, setClock] = useState(Date.now());
    const [date, setDate] = useState('');
    const [startTime, setStartTime] = useState('18:00');
    const [endTime, setEndTime] = useState('19:30');
    const [availability, setAvailability] = useState({ occupied: [], loading: false, error: '', checkedKey: '' });
    const [statusFilter, setStatusFilter] = useState('all');
    const [floorFilter, setFloorFilter] = useState('0');
    const toggleSection = (section) => setOpenSections((current) => ({ ...current, [section]: !current[section] }));

    const serverNow = new Date(clock + serverOffset);
    const monthEvents = useMemo(() => events
        .filter((event) => {
            const start = parseDate(event.start_time);
            const end = parseDate(event.end_time);
            const monthStart = new Date(serverNow.getFullYear(), serverNow.getMonth(), 1);
            const nextMonth = new Date(serverNow.getFullYear(), serverNow.getMonth() + 1, 1);
            return start < nextMonth && end >= monthStart;
        })
        .map((event) => ({ event, status: getStatus(event, serverNow) }))
        .filter(({ status }) => statusFilter === 'all' || status === statusFilter)
        .sort((a, b) => STATUS_ORDER[a.status] - STATUS_ORDER[b.status] || parseDate(a.event.start_time) - parseDate(b.event.start_time)),
    [events, serverNow.getFullYear(), serverNow.getMonth(), serverNow.getTime(), statusFilter]);

    const loadAvailability = useCallback(async () => {
        if (!date || !startTime || !endTime || endTime <= startTime || date < dateKey(new Date())) {
            setAvailability({ occupied: [], loading: false, error: t(date < dateKey(new Date()) ? 'customerUpdates.dateInPast' : 'customerUpdates.tableTimeInvalid'), checkedKey: '' });
            return;
        }
        setAvailability((current) => ({ ...current, loading: true, error: '' }));
        try {
            const { data } = await publicTableAvailabilityAPI.getOccupied({ date, start_time: `${startTime}:00`, end_time: `${endTime}:00` });
            setAvailability({ occupied: (data.occupied_tables || []).map(Number), loading: false, error: '', checkedKey: `${date}|${startTime}|${endTime}` });
        } catch {
            setAvailability((current) => ({ ...current, loading: false, error: t('customerUpdates.availabilityError') }));
        }
    }, [date, startTime, endTime, t]);

    useEffect(() => {
        let alive = true;
        Promise.all([restaurantAPI.get(), promotionAPI.getAll(), serverTimeAPI.get()])
            .then(([spaceResponse, eventResponse, timeResponse]) => {
                if (!alive) return;
                setGallery(spaceResponse.data);
                const eventData = eventResponse.data?.data ?? eventResponse.data;
                setEvents(Array.isArray(eventData) ? eventData : []);
                const offset = new Date(timeResponse.data.now).getTime() - Date.now();
                setServerOffset(offset);
                setDate((current) => current || dateKey(new Date(Date.now() + offset)));
            })
            .catch(() => alive && setError(t('customerUpdates.loadError')))
            .finally(() => alive && setLoading(false));
        const timer = setInterval(() => setClock(Date.now()), 30000);
        return () => { alive = false; clearInterval(timer); };
    }, [t]);

    useEffect(() => {
        if (!openSections.tables) return undefined;
        const timer = setTimeout(loadAvailability, 250);
        return () => clearTimeout(timer);
    }, [loadAvailability, openSections.tables]);

    const floors = useMemo(() => {
        const tables = gallery?.tables || [];
        return [...new Set(tables.map((table) => Number(table.floor ?? 0)))].sort((a, b) => a - b)
            .map((floor) => {
                const configuredZones = gallery?.zones?.[floor] || [];
                const zones = configuredZones.length ? configuredZones : [...new Set(tables.filter((table) => Number(table.floor ?? 0) === floor).map((table) => table.zone_code || 'A'))].sort().map((zone_code) => ({ zone_code, row_count: 1, column_count: 3 }));
                return { floor, zones };
            });
    }, [gallery]);
    const visibleFloors = floorFilter === 'all' ? floors : floors.filter(({ floor }) => String(floor) === floorFilter);

    const formatDateTime = (value) => new Intl.DateTimeFormat(i18n.language === 'en' ? 'en-US' : 'vi-VN', {
        day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).format(parseDate(value));
    const availabilityIsCurrent = availability.checkedKey === `${date}|${startTime}|${endTime}`;

    const statusLabel = (status) => t(`customerUpdates.status.${status}`);
    const filters = ['all', 'ongoing', 'upcoming', 'ended'];

    return (
        <main className="customer-updates-page">
            <div className="customer-updates-container">
                <h1>{t('customerUpdates.title')}</h1>
                <Section title={t('customerUpdates.emptyTables')} icon="fa-chair" open={openSections.tables} onToggle={() => toggleSection('tables')}>
                    <p className="updates-description">{t('customerUpdates.tableIntro')}</p>
                    <div className="availability-controls">
                        <label>{t('customerUpdates.date')}<input type="date" value={date} min={dateKey(serverNow)} onChange={(event) => setDate(event.target.value)} /></label>
                        <label>{t('customerUpdates.startTime')}<input type="time" value={startTime} onChange={(event) => setStartTime(event.target.value)} /></label>
                        <label>{t('customerUpdates.endTime')}<input type="time" value={endTime} onChange={(event) => setEndTime(event.target.value)} /></label>
                        <button type="button" className="updates-refresh" onClick={loadAvailability} disabled={availability.loading}><i className="fas fa-sync-alt" /> {t('customerUpdates.check')}</button>
                    </div>
                    <p className="updates-note">{t('customerUpdates.availabilityNote')}</p>
                    <div className="table-legend">
                        <span><i className="table-dot available" />{t('customerUpdates.available')}</span>
                        <span><i className="table-dot occupied" />{t('customerUpdates.occupied')}</span>
                    </div>
                    <div className="floor-filter-row">
                        <label htmlFor="updates-floor-filter">{t('customerUpdates.floorFilter')}</label>
                        <select id="updates-floor-filter" value={floorFilter} onChange={(event) => setFloorFilter(event.target.value)}>
                            <option value="all">{t('customerUpdates.allFloors')}</option>
                            {floors.map(({ floor }) => <option value={String(floor)} key={floor}>{t('customerUpdates.floor', { floor: floor === 0 ? t('customerUpdates.groundFloor') : floor })}</option>)}
                        </select>
                    </div>
                    {availability.error && <p className="updates-error" role="alert">{availability.error}</p>}
                    {availability.loading && <p className="updates-muted" aria-live="polite">{t('customerUpdates.checking')}</p>}
                    {!loading && !error && floors.length === 0 && <p className="updates-empty">{t('customerUpdates.noTables')}</p>}
                    <div className="floor-list">
                        {visibleFloors.map(({ floor, zones }) => (
                            <div className="floor-card" key={floor}>
                                <h3>{t('customerUpdates.floor', { floor: floor === 0 ? t('customerUpdates.groundFloor') : floor })}</h3>
                                {zones.map(({ zone_code: zone, row_count: rows, column_count: columns }) => {
                                    const zoneTables = (gallery?.tables || []).filter((table) => Number(table.floor ?? 0) === floor && (table.zone_code || 'A') === zone);
                                    return <div className="table-zone" key={`${floor}-${zone}`}><h4>{t('customerUpdates.zone', { zone })}</h4><div className="table-map-scroll"><div className="table-map" style={{ gridTemplateColumns: `repeat(${columns}, minmax(72px, 1fr))`, gridTemplateRows: `repeat(${rows}, minmax(72px, auto))` }}>
                                        {Array.from({ length: rows * columns }, (_, index) => {
                                            const x = index % columns;
                                            const y = Math.floor(index / columns);
                                            const table = zoneTables.find((item) => Number(item.map_x) === x && Number(item.map_y) === y);
                                            if (!table) return <div key={`${zone}-${x}-${y}`} className="map-table-slot" aria-hidden="true" />;
                                            const occupied = availability.occupied.includes(Number(table.table_number));
                                            const availabilityClass = availabilityIsCurrent && !availability.loading && !availability.error ? (occupied ? 'is-occupied' : 'is-available') : 'is-pending';
                                            return <div key={table.restaurant_table_id} className={`map-table ${availabilityClass}`} title={`${t('restaurant.table', { number: table.table_number })} · ${availabilityIsCurrent && !availability.loading && !availability.error ? (occupied ? t('customerUpdates.occupied') : t('customerUpdates.available')) : t('customerUpdates.notChecked')}`}>
                                                <span className="map-table-shape" style={{ width: table.capacity === 5 ? '50%' : table.capacity === 2 ? '68%' : table.capacity === 10 ? '88%' : '100%', minWidth: 56, minHeight: table.capacity === 10 ? 78 : table.capacity === 2 ? 56 : 46 }}>
                                                    <strong>{t('restaurant.table', { number: table.table_number })}</strong>
                                                    <span>{t('restaurant.capacity', { count: table.capacity || 0 })}</span>
                                                    <small>{availabilityClass === 'is-pending' ? t('customerUpdates.notCheckedShort') : t('customerUpdates.guestCount', { count: table.capacity || 0 })}</small>
                                                </span>
                                            </div>;
                                        })}
                                    </div></div></div>;
                                })}
                            </div>
                        ))}
                    </div>
                </Section>

                <Section title={t('customerUpdates.discountSchedule')} icon="fa-tags" open={openSections.events} onToggle={() => toggleSection('events')}>
                    <p className="updates-description">{t('customerUpdates.eventMonth', { month: new Intl.DateTimeFormat(i18n.language === 'en' ? 'en-US' : 'vi-VN', { month: 'long', year: 'numeric' }).format(serverNow) })}</p>
                    <div className="event-filters" role="group" aria-label={t('customerUpdates.statusFilter')}>
                        {filters.map((filter) => <button type="button" key={filter} aria-pressed={statusFilter === filter} className={statusFilter === filter ? 'is-active' : ''} onClick={() => setStatusFilter(filter)}>{filter === 'all' ? t('customerUpdates.all') : statusLabel(filter)}</button>)}
                    </div>
                    {loading ? <p className="updates-muted">{t('customerUpdates.loading')}</p> : error ? <p className="updates-error" role="alert">{error}</p> : monthEvents.length === 0 ? <p className="updates-empty">{t('customerUpdates.noEvents')}</p> : (
                        <div className="customer-event-list">{monthEvents.map(({ event, status }) => <article className={`customer-event status-${status}`} key={event.sale_off_id}>
                            <div className="customer-event-main"><div className="customer-event-heading"><h3>{t(event.name, { ns: 'legacy', keySeparator: false })}</h3><span className={`event-status status-pill-${status}`}>{statusLabel(status)}</span></div><p><i className="far fa-clock" aria-hidden="true" /> <time>{formatDateTime(event.start_time)}</time><span aria-hidden="true"> → </span><time>{formatDateTime(event.end_time)}</time></p></div>
                            <div className="customer-event-discount"><span>{t('customerUpdates.discount')}</span><strong>{Number(event.sale_off_percentage)}%</strong></div>
                        </article>)}</div>
                    )}
                </Section>
            </div>
        </main>
    );
}
