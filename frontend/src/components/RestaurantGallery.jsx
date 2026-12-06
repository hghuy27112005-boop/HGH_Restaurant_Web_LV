import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { restaurantAPI } from '../services/api';
import { Modal } from './Shared';

export const localizedRestaurantText = (item, field, language) => item?.[`${field}_${language?.startsWith('en') ? 'en' : 'vi'}`] || '';

export function useRestaurantGallery({ photosOnly = false } = {}) {
    const [data, setData] = useState({ photos: [], tables: [], types: [], type_photos: {}, zones: {} });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(false);
    const [attempt, setAttempt] = useState(0);
    useEffect(() => {
        let active = true;
        setLoading(true);
        setError(false);
        (photosOnly ? restaurantAPI.getPublicSpace() : restaurantAPI.get()).then((response) => {
            if (active) setData(photosOnly ? { photos: response.data.photos || [], tables: [], types: [], type_photos: {}, zones: {} } : response.data);
        })
            .catch(() => { if (active) setError(true); })
            .finally(() => { if (active) setLoading(false); });
        return () => { active = false; };
    }, [attempt, photosOnly]);
    return { data, loading, error, reload: () => setAttempt((value) => value + 1) };
}

export function RestaurantImage({ photo, className = '' }) {
    const { t, i18n } = useTranslation();
    const [failed, setFailed] = useState(false);
    useEffect(() => setFailed(false), [photo?.url]);
    return photo?.url && !failed
        ? <img src={photo.url} alt={localizedRestaurantText(photo, 'caption', i18n.language)} loading="lazy" className={`w-full object-cover ${className}`} onError={() => setFailed(true)} />
        : <div className={`restaurant-photo-empty flex w-full items-center justify-center rounded-lg bg-gray-100 p-4 text-center text-gray-500 ${className}`}>{t('restaurant.empty')}</div>;
}

export function PhotoGallery({ photos = [] }) {
    const { t, i18n } = useTranslation();
    const [activePhoto, setActivePhoto] = useState(null);
    if (!photos.length) return <RestaurantImage className="min-h-28" />;
    return <>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {photos.map((photo) => <button type="button" key={photo.id} onClick={() => setActivePhoto(photo)} className="min-w-0 overflow-hidden rounded-lg border border-gray-200 bg-white text-left focus-visible:outline-2 focus-visible:outline-red-600">
                <RestaurantImage photo={photo} className="h-40" />
                <span className="block break-words p-3 text-sm text-gray-800">{localizedRestaurantText(photo, 'caption', i18n.language)}
                    {photo.is_illustration && <span className="mt-1 block text-xs text-gray-500">{t('restaurant.illustration')}</span>}
                </span>
            </button>)}
        </div>
        {activePhoto && <Modal isOpen title={localizedRestaurantText(activePhoto, 'caption', i18n.language)} onClose={() => setActivePhoto(null)} showHeaderClose cancelText={t('restaurant.close')} className="max-w-4xl">
            <RestaurantImage photo={activePhoto} className="max-h-[65dvh] object-contain" />
            {activePhoto.is_illustration && <p className="mt-2 text-sm text-gray-600">{t('restaurant.illustration')}</p>}
        </Modal>}
    </>;
}

export function RestaurantSpace({ gallery }) {
    return null;
}

export function TablePhotoBrowser({ gallery, selected = [], unavailable = [], onSelect, checking }) {
    const { t, i18n } = useTranslation();
    const [number, setNumber] = useState('');
    const table = gallery.data.tables.find((item) => String(item.table_number) === number);
    return <section className="restaurant-gallery mt-4 rounded-lg border border-gray-200 bg-white p-3">
        <h4 className="font-bold text-gray-800">{t('restaurant.view')}</h4>
        <p className="mb-3 text-sm text-gray-600">{t('restaurant.viewHint')}</p>
        {gallery.loading ? <p role="status">{t('restaurant.loading')}</p> : gallery.error ? <div role="alert"><p>{t('restaurant.loadError')}</p><button type="button" className="underline" onClick={gallery.reload}>{t('restaurant.retry')}</button></div> : <>
            <label className="block text-sm font-semibold">{t('restaurant.browse')}
                <select className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-800" value={number} onChange={(event) => setNumber(event.target.value)}>
                    <option value="">—</option>
                    {gallery.data.tables.map((item) => <option key={item.table_number} value={item.table_number}>{t('restaurant.table', { number: item.table_number })} · {t('restaurant.capacity', { count: item.capacity })}</option>)}
                </select>
            </label>
            {table && <div className="mt-3 space-y-3">
                <div><h5 className="font-bold">{t('restaurant.table', { number: table.table_number })} · {t('restaurant.capacity', { count: table.capacity })}</h5>
                    {localizedRestaurantText(table, 'area', i18n.language) && <p className="break-words text-sm text-gray-600">{localizedRestaurantText(table, 'area', i18n.language)}</p>}
                    <p className="break-words text-sm text-gray-600">{localizedRestaurantText(table, 'description', i18n.language) || t('restaurant.noDetails')}</p>
                </div>
                <PhotoGallery photos={table.photos} />
                {unavailable.includes(table.table_number) && <p className="text-sm text-gray-600">{t('restaurant.unavailable')}</p>}
                <button type="button" disabled={checking || unavailable.includes(table.table_number) || selected.includes(table.table_number)} onClick={() => onSelect(table.table_number)} className="w-full rounded-lg bg-red-600 px-4 py-2 font-semibold text-white disabled:opacity-50 sm:w-auto">{t(selected.includes(table.table_number) ? 'restaurant.selected' : 'restaurant.choose')}</button>
            </div>}
        </>}
    </section>;
}
