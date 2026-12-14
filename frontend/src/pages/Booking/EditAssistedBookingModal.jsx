import SeatingSelection from '../../components/SeatingSelection';
import React, { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { SeatingSummary, defaultSeatingPreferences } from '../../components/SeatingPicker';
import { useRestaurantGallery } from '../../components/RestaurantGallery';
import { Modal } from '../../components/Shared';
import { selectionDetails } from '../../utils/seating';
import { earliestBookingArrivalForDate, preparationMinutesForPortions } from '../../utils/orderSchedule';
import { bookingService } from '../../services/api';
import IngredientLimitModal from '../../components/IngredientLimitModal';
import { translateIngredients } from '../Menu/DishDetailPage';

const toLocalDateStr = (value) => new Date(value.getTime() - value.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const toLocalTimeStr = (value) => `${String(value.getHours()).padStart(2, '0')}:${String(value.getMinutes()).padStart(2, '0')}`;

export default function EditAssistedBookingModal({ isOpen, bill, attemptsLeft, getServerNow, onClose, onSaved }) {
    const { t, i18n } = useTranslation();
    const legacy = (key) => t(key, { ns: 'legacy', keySeparator: false });
    const gallery = useRestaurantGallery();
    const [date, setDate] = useState('');
    const [start, setStart] = useState('');
    const [end, setEnd] = useState('');
    const [preferences, setPreferences] = useState(defaultSeatingPreferences);
    const [selected, setSelected] = useState([]);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [stock, setStock] = useState(null);
    useEffect(() => {
        if (!isOpen || !bill) return;
        setDate(String(bill.booking_table.booking_date).slice(0, 10));
        setStart(bill.booking_table.start_time.slice(0, 5));
        setEnd(bill.booking_table.end_time.slice(0, 5));
        setSelected(bill.booking_table.table_numbers.map(Number));
        setPreferences({ ...defaultSeatingPreferences, guest_count: bill.guest_count, together: bill.seating_together });
        setConfirm(false); setError(''); setStock(null);
    }, [isOpen, bill]);
    const details = selectionDetails(selected, gallery.data.tables, preferences.guest_count, preferences.together, preferences.floor_mode === 'required' ? preferences.floor : null);
    const startDate = new Date(`${date}T${start}`);
    const endDate = new Date(`${date}T${end}`);
    const portionCount = (bill?.items || bill?.order?.items || []).reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);
    const preparationMinutes = preparationMinutesForPortions(portionCount);
    const serverNow = getServerNow();
    const minDate = toLocalDateStr(serverNow);
    const maxDate = toLocalDateStr(new Date(serverNow.getTime() + 60 * 24 * 60 * 60 * 1000));
    const earliestStart = earliestBookingArrivalForDate(serverNow, date || minDate, preparationMinutes);
    const minStartTime = date === toLocalDateStr(earliestStart) ? toLocalTimeStr(earliestStart) : '07:00';
    const earliestStartLabel = earliestStart.toLocaleString(i18n.language === 'en' ? 'en-US' : 'vi-VN', { dateStyle: 'short', timeStyle: 'short' });
    const dateTimeError = (() => {
        if (!date) return legacy('Vui lòng chọn ngày và nhập đầy đủ giờ đến, giờ về.');
        if (date < minDate) return legacy('Không thể đặt bàn cho ngày trong quá khứ.');
        if (date > maxDate) return legacy('Bạn chỉ có thể đặt bàn trong vòng 60 ngày tới.');
        if (!start || !end) return legacy('Vui lòng chọn ngày và nhập đầy đủ giờ đến, giờ về.');
        if (start < '07:00') return legacy('Giờ mở cửa là từ 07:00 sáng. Vui lòng chọn giờ khác.');
        if (end > '22:00') return legacy('Giờ đóng cửa là 22:00. Vui lòng nhập giờ về không quá 22:00.');
        if (endDate <= startDate) return legacy('Giờ về phải sau giờ đến.');
        if (endDate - startDate > 90 * 60000) return legacy('Chỉ được đặt bàn tối đa 90 phút. Vui lòng chỉnh lại thời gian.');
        if (startDate < earliestStart) return `${legacy('Món đặt trước cần đủ thời gian chuẩn bị. Giờ đến sớm nhất có thể chọn:')} ${earliestStartLabel}`;
        return null;
    })();
    const timeValid = !dateTimeError;
    const changed = date !== String(bill?.booking_table?.booking_date).slice(0, 10) || start !== bill?.booking_table?.start_time?.slice(0, 5)
        || end !== bill?.booking_table?.end_time?.slice(0, 5) || selected.join(',') !== [...(bill?.booking_table?.table_numbers || [])].sort((a, b) => a - b).join(',')
        || Number(preferences.guest_count) !== bill?.guest_count || preferences.together !== bill?.seating_together;
    const canSave = details.valid && timeValid && changed && !busy && attemptsLeft > 0;
    const save = async () => {
        if (!canSave) return;
        setBusy(true); setError('');
        try {
            const { data } = await bookingService.modifyBooking({ order_id: bill.order_id, tables: selected, start_date: date, start_time: start, end_time: end,
                guest_count: Number(preferences.guest_count), together: preferences.together, required_floor: preferences.floor_mode === 'required' ? preferences.floor : null });
            setConfirm(false); onSaved?.({ date, attemptsLeft: data.modify_attempts_left });
        } catch (exception) {
            setConfirm(false);
            if (exception.response?.data?.stock_status) setStock(exception.response.data);
            else setError(exception.response?.data?.message || t('seating.error'));
        } finally { setBusy(false); }
    };
    return <>
        <Modal isOpen={isOpen} title={legacy('Chỉnh sửa thông tin đặt bàn')} className="max-w-3xl" onClose={() => { if (!busy) onClose(); }} onConfirm={() => setConfirm(true)} confirmDisabled={!canSave} confirmText={legacy('Lưu thay đổi')} cancelText={t('restaurant.close')}>
            <div className="restaurant-gallery space-y-4">
                <p className="text-sm">{legacy('Đơn hàng')} {bill?.order_stt || bill?.order_id}</p>
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <label className="text-sm font-semibold">{legacy('Ngày đặt')}<input type="date" min={minDate} max={maxDate} value={date} onChange={(event) => setDate(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" /></label>
                    <label className="text-sm font-semibold">{legacy('Giờ đến')}<input type="time" min={minStartTime} max="22:00" value={start} onChange={(event) => setStart(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" /></label>
                    <label className="text-sm font-semibold">{legacy('Giờ về')}<input type="time" min={start || '07:00'} max="22:00" value={end} onChange={(event) => setEnd(event.target.value)} className="mt-1 w-full rounded-lg border border-gray-300 bg-white p-2 text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100" /></label>
                </div>
                {preparationMinutes > 0 && <p className="rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">{legacy('Món đặt trước cần khoảng')} {preparationMinutes} {legacy('phút chuẩn bị dự tính. Giờ đến sớm nhất:')} {earliestStartLabel}. {legacy('Thời gian này chỉ là ước tính.')}</p>}
                {timeValid ? <SeatingSelection showStepTitle={false} gallery={gallery} date={date} startTime={start} endTime={end} orderId={bill?.order_id} portionCount={portionCount} preferences={preferences} onPreferencesChange={setPreferences} selected={selected} onSelectionChange={setSelected} /> : <p className="text-sm text-red-600 dark:text-red-400">{dateTimeError}</p>}
                {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
            </div>
        </Modal>
        <Modal isOpen={confirm} title={legacy('Xác nhận chỉnh sửa đơn')} onClose={() => { if (!busy) setConfirm(false); }} onConfirm={save} confirmDisabled={!canSave} confirmText={t(busy ? 'restaurant.busy' : 'seating.confirm')} cancelText={t('restaurant.cancel')}>
            <SeatingSummary numbers={selected} tables={gallery.data.tables} preferences={preferences} />
            <p className="mt-3 text-sm">{legacy('Việc chỉnh sửa sẽ tiêu hao')} <strong>{legacy('1 lượt chỉnh sửa đơn')}</strong> {legacy('trong tuần (hiện còn')} {attemptsLeft} {legacy('lượt). Đơn không cần thanh toán lại.')}</p>
        </Modal>
        <IngredientLimitModal isOpen={!!stock} onClose={() => setStock(null)} stock={stock} formatIngredient={translateIngredients} />
    </>;
}
