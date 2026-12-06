import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { publicTableAvailabilityAPI, serverTimeAPI } from '../services/api';

const pad = (value) => String(value).padStart(2, '0');
const dateKey = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;

export default function TableAvailabilityPanel({ gallery }) {
    const { t } = useTranslation();
    const [today, setToday] = useState(dateKey(new Date()));
    const [date, setDate] = useState('');
    const [startTime, setStartTime] = useState('18:00');
    const [endTime, setEndTime] = useState('19:30');
    const [floorFilter, setFloorFilter] = useState('all');
    const [availability, setAvailability] = useState({ occupied: [], loading: false, error: '', checkedKey: '' });
    const scheduleKey = `${date}|${startTime}|${endTime}`;

    useEffect(() => {
        let active = true;
        serverTimeAPI.get().then(({ data }) => {
            if (!active || !data?.now) return;
            const offset = new Date(data.now).getTime() - Date.now();
            const serverDate = dateKey(new Date(Date.now() + offset));
            setToday(serverDate);
            setDate((current) => current || serverDate);
        }).catch(() => {
            if (active) setDate((current) => current || dateKey(new Date()));
        });
        return () => { active = false; };
    }, []);

    const checkAvailability = useCallback(async () => {
        if (!date || date < today || !startTime || !endTime || endTime <= startTime) {
            const errorKey = date && date < today ? 'customerUpdates.dateInPast' : 'customerUpdates.tableTimeInvalid';
            setAvailability({ occupied: [], loading: false, error: t(errorKey), checkedKey: '' });
            return;
        }
        setAvailability((current) => ({ ...current, loading: true, error: '' }));
        try {
            const { data } = await publicTableAvailabilityAPI.getOccupied({
                date, start_time: `${startTime}:00`, end_time: `${endTime}:00`,
            });
            setAvailability({ occupied: (data.occupied_tables || []).map(Number), loading: false, error: '', checkedKey: scheduleKey });
        } catch {
            setAvailability((current) => ({ ...current, loading: false, error: t('customerUpdates.availabilityError') }));
        }
    }, [date, endTime, scheduleKey, startTime, t, today]);

    useEffect(() => {
        if (!date) return undefined;
        const timer = window.setTimeout(checkAvailability, 250);
        return () => window.clearTimeout(timer);
    }, [checkAvailability, date]);

    const floors = useMemo(() => {
        const tables = gallery.data.tables || [];
        return [...new Set(tables.map((table) => Number(table.floor ?? 0)))].sort((a, b) => a - b).map((floor) => {
            const configured = gallery.data.zones?.[floor] || [];
            const zones = configured.length
                ? configured
                : [...new Set(tables.filter((table) => Number(table.floor ?? 0) === floor).map((table) => table.zone_code || 'A'))]
                    .sort().map((zone_code) => ({ zone_code, row_count: 1, column_count: 3 }));
            return { floor, zones };
        });
    }, [gallery.data.tables, gallery.data.zones]);
    const visibleFloors = floorFilter === 'all' ? floors : floors.filter(({ floor }) => String(floor) === floorFilter);
    const availabilityIsCurrent = availability.checkedKey === scheduleKey;

    return <section className="restaurant-availability-view space-y-4 rounded-xl border border-gray-200 bg-white p-4">
        <p className="updates-description">{t('customerUpdates.tableIntro')}</p>
        <div className="availability-controls">
            <label>{t('customerUpdates.date')}<input type="date" value={date} min={today} onChange={(event) => setDate(event.target.value)} /></label>
            <label>{t('customerUpdates.startTime')}<input type="time" value={startTime} onChange={(event) => setStartTime(event.target.value)} /></label>
            <label>{t('customerUpdates.endTime')}<input type="time" value={endTime} onChange={(event) => setEndTime(event.target.value)} /></label>
            <button type="button" className="updates-refresh" onClick={checkAvailability} disabled={availability.loading}>
                <i className="fas fa-sync-alt" aria-hidden="true" /> {t('customerUpdates.check')}
            </button>
        </div>
        <p className="updates-note">{t('customerUpdates.availabilityNote')}</p>
        <div className="table-legend">
            <span><i className="table-dot available" />{t('customerUpdates.available')}</span>
            <span><i className="table-dot occupied" />{t('customerUpdates.occupied')}</span>
        </div>
        <div className="floor-filter-row">
            <label htmlFor="admin-availability-floor-filter">{t('customerUpdates.floorFilter')}</label>
            <select id="admin-availability-floor-filter" value={floorFilter} onChange={(event) => setFloorFilter(event.target.value)}>
                <option value="all">{t('customerUpdates.allFloors')}</option>
                {floors.map(({ floor }) => <option value={String(floor)} key={floor}>{t('customerUpdates.floor', { floor: floor === 0 ? t('customerUpdates.groundFloor') : floor })}</option>)}
            </select>
        </div>
        {availability.error && <p className="updates-error" role="alert">{availability.error}</p>}
        {availability.loading && <p className="updates-muted" aria-live="polite">{t('customerUpdates.checking')}</p>}
        {floors.length === 0 ? <p className="updates-empty">{t('customerUpdates.noTables')}</p> : <div className="floor-list">
            {visibleFloors.map(({ floor, zones }) => <div className="floor-card" key={floor}>
                <h3>{t('customerUpdates.floor', { floor: floor === 0 ? t('customerUpdates.groundFloor') : floor })}</h3>
                {zones.map(({ zone_code: zone, row_count: rows, column_count: columns }) => {
                    const zoneTables = gallery.data.tables.filter((table) => Number(table.floor ?? 0) === floor && (table.zone_code || 'A') === zone);
                    return <div className="table-zone" key={`${floor}-${zone}`}>
                        <h4>{t('customerUpdates.zone', { zone })}</h4>
                        <div className="table-map-scroll"><div className="table-map" style={{ gridTemplateColumns: `repeat(${columns}, minmax(72px, 1fr))`, gridTemplateRows: `repeat(${rows}, minmax(72px, auto))` }}>
                            {Array.from({ length: rows * columns }, (_, index) => {
                                const x = index % columns;
                                const y = Math.floor(index / columns);
                                const table = zoneTables.find((item) => Number(item.map_x) === x && Number(item.map_y) === y);
                                if (!table) return <div key={`${zone}-${x}-${y}`} className="map-table-slot" aria-hidden="true" />;
                                const occupied = availability.occupied.includes(Number(table.table_number));
                                const checked = availabilityIsCurrent && !availability.loading && !availability.error;
                                const availabilityClass = checked ? (occupied ? 'is-occupied' : 'is-available') : 'is-pending';
                                const status = checked ? (occupied ? t('customerUpdates.occupied') : t('customerUpdates.available')) : t('customerUpdates.notChecked');
                                return <div key={table.restaurant_table_id} className={`map-table ${availabilityClass}`} title={`${t('restaurant.table', { number: table.table_number })} · ${status}`}>
                                    <span className="map-table-shape" style={{ width: table.capacity === 5 ? '50%' : table.capacity === 2 ? '68%' : table.capacity === 10 ? '88%' : '100%', minWidth: 56, minHeight: table.capacity === 10 ? 78 : table.capacity === 2 ? 56 : 46 }}>
                                        <strong>{t('restaurant.table', { number: table.table_number })}</strong>
                                        <span>{t('restaurant.capacity', { count: table.capacity || 0 })}</span>
                                        <small>{checked ? status : t('customerUpdates.notCheckedShort')}</small>
                                    </span>
                                </div>;
                            })}
                        </div></div>
                    </div>;
                })}
            </div>)}
        </div>}
    </section>;
}
