import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { notificationAPI } from '../services/api';

const PREPARATION_REMINDER_TYPE = 'kitchen_prep_reminder';
const CANCELLATION_REQUEST_TYPE = 'cancellation_request';
const KITCHEN_COMPLETED_TYPE = 'kitchen_order_completed';
const KITCHEN_SHORTAGE_TYPE = 'kitchen_stock_shortage';
const COURIER_CLAIMED_TYPE = 'courier_claimed';
const COURIER_ARRIVED_TYPE = 'courier_arrived';
const PAGE_SIZE = 10;

const ADMIN_ORDER_NOTICE_TYPES = [PREPARATION_REMINDER_TYPE, CANCELLATION_REQUEST_TYPE, KITCHEN_COMPLETED_TYPE, KITCHEN_SHORTAGE_TYPE, COURIER_CLAIMED_TYPE, COURIER_ARRIVED_TYPE];

const sortNewestFirst = (items) => [...items].sort((left, right) => {
    const dateDifference = Date.parse(right.created_at) - Date.parse(left.created_at);
    return dateDifference || Number(right.id) - Number(left.id);
});

const reminderDestination = (notification) => {
    if (notification.type === KITCHEN_SHORTAGE_TYPE) return '/admin/staff-interaction';
    const key = String(notification.event_key || '');
    const match = key.match(/^kitchen-prep-(booking|delivery):\d+:(.+)$/);
    if (match) return match[1] === 'booking' ? '/admin/orders/bookings' : '/admin/orders/deliveries';

    const text = (String(notification.title || '') + ' ' + String(notification.message || '')).toLowerCase();
    if (/delivery|ship|đặt ship|đơn giao/.test(text)) return '/admin/orders/deliveries';
    return /booking|table|đặt bàn/.test(text) ? '/admin/orders/bookings' : '/admin/orders/deliveries';
};

const AdminKitchenPreparationBell = ({ isDarkAppearance = false }) => {
    const { t, i18n } = useTranslation();
    const navigate = useNavigate();
    const rootRef = useRef(null);
    const loadingMoreRef = useRef(false);
    const [open, setOpen] = useState(false);
    const [notifications, setNotifications] = useState([]);
    const [unreadCount, setUnreadCount] = useState(0);
    const [nextCursor, setNextCursor] = useState(null);
    const [loading, setLoading] = useState(true);
    const [loadingMore, setLoadingMore] = useState(false);
    const [error, setError] = useState('');

    const refresh = useCallback(async () => {
        try {
            const response = await notificationAPI.getAll({ types: ADMIN_ORDER_NOTICE_TYPES.join(','), limit: PAGE_SIZE });
            const latest = response.data?.data || [];
            setNotifications((current) => {
                const latestIds = new Set(latest.map((item) => item.id));
                const merged = sortNewestFirst([...latest, ...current.filter((item) => !latestIds.has(item.id))]);
                return merged;
            });
            setUnreadCount(response.data?.unread_count || 0);
            setNextCursor(response.data?.next_cursor || null);
            setError('');
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('notifications.loadError'));
        } finally {
            setLoading(false);
        }
    }, [t]);

    useEffect(() => {
        refresh();
        const interval = window.setInterval(refresh, 30000);
        return () => window.clearInterval(interval);
    }, [refresh]);

    useEffect(() => {
        if (!open) return undefined;
        const closeOnOutsideClick = (event) => {
            if (!rootRef.current?.contains(event.target)) setOpen(false);
        };
        const closeOnEscape = (event) => {
            if (event.key === 'Escape') setOpen(false);
        };
        document.addEventListener('pointerdown', closeOnOutsideClick);
        document.addEventListener('keydown', closeOnEscape);
        return () => {
            document.removeEventListener('pointerdown', closeOnOutsideClick);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [open]);

    const openReminder = async (notification) => {
        if (!notification.is_read) {
            try {
                await notificationAPI.markRead(notification.id);
                setNotifications((items) => items.map((item) => (
                    item.id === notification.id ? { ...item, is_read: true } : item
                )));
                setUnreadCount((count) => Math.max(0, count - 1));
            } catch (requestError) {
                setError(requestError.response?.data?.message || t('notifications.markReadError'));
            }
        }
        setOpen(false);
        navigate(reminderDestination(notification));
    };

    const loadMore = async () => {
        if (!nextCursor || loadingMoreRef.current) return;
        loadingMoreRef.current = true;
        setLoadingMore(true);
        try {
            const response = await notificationAPI.getAll({
                types: ADMIN_ORDER_NOTICE_TYPES.join(','),
                limit: PAGE_SIZE,
                cursor: nextCursor,
            });
            const older = response.data?.data || [];
            setNotifications((current) => {
                const currentIds = new Set(current.map((item) => item.id));
                const merged = sortNewestFirst([...current, ...older.filter((item) => !currentIds.has(item.id))]);
                return merged;
            });
            setUnreadCount(response.data?.unread_count || 0);
            setNextCursor(response.data?.next_cursor || null);
            setError('');
        } catch (requestError) {
            setError(requestError.response?.data?.message || t('notifications.loadError'));
        } finally {
            loadingMoreRef.current = false;
            setLoadingMore(false);
        }
    };

    const appearance = isDarkAppearance ? 'text-white hover:bg-white/10' : 'text-red-600 hover:bg-red-50';
    const panelAppearance = isDarkAppearance
        ? 'border-gray-700 bg-gray-900 text-gray-100'
        : 'border-gray-200 bg-white text-gray-800';

    return (
        <div ref={rootRef} className="fixed right-[3.75rem] top-3 z-30">
            <button
                type="button"
                title={t('common.notifications')}
                aria-label={unreadCount ? t('notifications.unreadCount', { count: unreadCount }) : t('common.notifications')}
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                className={'relative flex h-10 w-10 items-center justify-center rounded-full transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-400 ' + appearance}
            >
                <i className="fas fa-bell text-lg" aria-hidden="true" />
                {unreadCount > 0 && <span className="absolute -right-0.5 -top-0.5 min-w-5 rounded-full bg-red-600 px-1 text-center text-xs font-bold leading-5 text-white">{unreadCount > 99 ? '99+' : unreadCount}</span>}
            </button>

            {open && (
                <section
                    aria-label={t('notifications.preparationReminderTitle')}
                    className={'absolute right-0 z-50 mt-2 w-[min(92vw,24rem)] overflow-hidden rounded-xl border shadow-xl ' + panelAppearance}
                >
                    <div className={'flex items-center justify-between border-b px-4 py-3 ' + (isDarkAppearance ? 'border-gray-700' : 'border-gray-200')}>
                        <h2 className="font-bold">{t('notifications.preparationReminderTitle')}</h2>
                        <button type="button" onClick={() => setOpen(false)} aria-label={t('notifications.close')} className="min-h-8 min-w-8 rounded text-gray-500 hover:text-red-600">×</button>
                    </div>

                    {error && <p role="alert" className={'border-b px-4 py-2 text-sm ' + (isDarkAppearance ? 'border-red-900 bg-red-950 text-red-200' : 'border-red-200 bg-red-50 text-red-700')}>{error}</p>}
                    <div className="max-h-[min(65vh,440px)] overflow-y-auto">
                        {loading ? (
                            <p role="status" className="px-4 py-8 text-center text-sm text-gray-500">{t('notifications.loading')}</p>
                        ) : notifications.length === 0 ? (
                            <p className="px-4 py-8 text-center text-sm text-gray-500">{t('notifications.preparationReminderEmpty')}</p>
                        ) : notifications.map((notification) => (
                            <button
                                key={notification.id}
                                type="button"
                                onClick={() => openReminder(notification)}
                                className={'block w-full border-b px-4 py-3 text-left transition ' + (notification.is_read
                                    ? (isDarkAppearance ? 'border-gray-800 bg-gray-900 hover:bg-gray-800' : 'border-gray-200 bg-white hover:bg-gray-50')
                                    : (isDarkAppearance ? 'border-gray-800 bg-red-950/50 hover:bg-red-950' : 'border-gray-200 bg-red-50/70 hover:bg-red-50'))}
                            >
                                <span className="flex items-start justify-between gap-3">
                                    <span className="text-sm font-semibold">{notification.title}</span>
                                    {!notification.is_read && <span className="mt-1 h-2 w-2 flex-shrink-0 rounded-full bg-red-600" aria-label={t('notifications.unread')} />}
                                </span>
                                <span className={'mt-1 block break-words text-sm leading-5 ' + (isDarkAppearance ? 'text-gray-300' : 'text-gray-600')}>{notification.message}</span>
                                <time className="mt-2 block text-xs text-gray-400">{new Date(notification.created_at).toLocaleString(i18n.resolvedLanguage?.startsWith('en') ? 'en-US' : 'vi-VN')}</time>
                            </button>
                        ))}
                        {!loading && nextCursor && (
                            <button type="button" onClick={loadMore} disabled={loadingMore} className={'w-full min-h-11 px-4 py-3 text-sm font-semibold disabled:opacity-60 ' + (isDarkAppearance ? 'text-red-300 hover:bg-gray-800' : 'text-red-700 hover:bg-red-50')}>
                                {loadingMore ? t('notifications.loading') : t('notifications.loadMore')}
                            </button>
                        )}
                    </div>
                </section>
            )}
        </div>
    );
};

export default AdminKitchenPreparationBell;
