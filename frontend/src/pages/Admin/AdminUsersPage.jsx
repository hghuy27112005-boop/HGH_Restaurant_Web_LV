import i18n from '../../i18n.js';
import React, { useState, useEffect, useCallback } from 'react';
import { adminAPI } from '../../services/api';
import axiosInstance from '../../services/api';
import { TableLoading, Button, Modal } from '../../components/Shared';
import { AdminPageShell, StatGrid, StatCard } from '../../components/AdminUI';
// Các hàm xuất Excel dùng chung, import từ orderTools (nằm trong thư mục Orders)
import { EXPORT_LIMIT, fetchAllRows, downloadXlsx, Pagination } from './Orders/orderTools';

const UNIT_OPTIONS = [
    { id: 'day', get label() { return i18n.t("Ngày", { ns: 'legacy', keySeparator: false }); } },
    { id: 'month', get label() { return i18n.t("Tháng", { ns: 'legacy', keySeparator: false }); } },
    { id: 'year', get label() { return i18n.t("Năm", { ns: 'legacy', keySeparator: false }); } },
];

const NO_SPIN = '[appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none';

const formatDateTime = (value) => value
    ? new Date(value).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN', {
        hour: '2-digit',
        minute: '2-digit',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
    })
    : '';

const AdminUsersPage = () => {
    const [users, setUsers] = useState([]);
    const [stats, setStats] = useState({});
    const [loading, setLoading] = useState(true);
    const [errorMessage, setErrorMessage] = useState(null);
    const [success, setSuccess] = useState(null);

    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);

    const [searchInput, setSearchInput] = useState('');
    const [appliedSearch, setAppliedSearch] = useState('');
    const [status, setStatus] = useState('');

    // Khóa / mở khóa
    const [lockTarget, setLockTarget] = useState(null);
    const [lockAmount, setLockAmount] = useState('');
    const [lockUnit, setLockUnit] = useState('day');
    const [unlockTarget, setUnlockTarget] = useState(null);
    const [busy, setBusy] = useState(false);
    const [exporting, setExporting] = useState(false);
    const [total, setTotal] = useState(0); // tổng số người khớp bộ lọc, dùng kiểm tra giới hạn xuất
    const [mailState, setMailState] = useState(null); // { status: 'sending' | 'done' | 'error', message }
    const [permissionTarget, setPermissionTarget] = useState(null);
    const [permissionDraft, setPermissionDraft] = useState([]);
    const [orderPermissionTarget, setOrderPermissionTarget] = useState(null);
    const [orderPermissionDraft, setOrderPermissionDraft] = useState([]);

    const fetchStats = useCallback(async () => {
        try {
            const res = await adminAPI.users.getStats();
            setStats(res.data?.data || {});
        } catch (err) {
            console.error(err);
        }
    }, []);

    const fetchUsers = useCallback(async (page = 1) => {
        try {
            setLoading(true);
            const params = { page };
            if (appliedSearch) params.search = appliedSearch;
            if (status) params.status = status;

            const response = await adminAPI.users.getAll(params);
            const payload = response.data;

            setUsers(payload.data || []);
            setCurrentPage(payload.pagination.current_page);
            setLastPage(payload.pagination.last_page);
            setTotal(payload.pagination.total);
        } catch (err) {
            setErrorMessage(i18n.t("Lỗi tải danh sách người dùng", { ns: 'legacy', keySeparator: false }));
            console.error(err);
        } finally {
            setLoading(false);
        }
    }, [appliedSearch, status]);

    // Đổi bất kỳ bộ lọc nào thì quay về trang 1
    useEffect(() => {
        fetchUsers(1);
    }, [fetchUsers]);

    useEffect(() => {
        fetchStats();
    }, [fetchStats]);

    const applySearch = () => setAppliedSearch(searchInput.trim());

    const handleSearchKeyDown = (e) => {
        if (e.key === 'Enter') applySearch();
    };

    // Xuất Excel theo bộ lọc đang áp dụng (giống dữ liệu bảng đang hiển thị)
    const handleExport = async () => {
        if (exporting) return;
        if (total > EXPORT_LIMIT) {
            setErrorMessage(document.documentElement.lang === 'en'
                ? `${total} users match the current filters, exceeding the export limit of ${EXPORT_LIMIT}. Narrow the filters and try again.`
                : `Có ${total} người dùng khớp bộ lọc, vượt giới hạn xuất ${EXPORT_LIMIT} người. Vui lòng thu hẹp bộ lọc rồi xuất lại.`);
            return;
        }
        try {
            setExporting(true);
            const rows = await fetchAllRows((p, per) => {
                const params = { page: p, per_page: per };
                if (appliedSearch) params.search = appliedSearch;
                if (status) params.status = status;
                return adminAPI.users.getAll(params);
            });
            await downloadXlsx(
                document.documentElement.lang === 'en' ? 'user-list.xlsx' : 'danh-sach-nguoi-dung.xlsx',
                i18n.t('Người dùng', { ns: 'legacy', keySeparator: false }),
                [
                    { header: 'STT', width: 7, type: 'number' },
                    { header: i18n.t('ID người dùng', { ns: 'legacy', keySeparator: false }), width: 10, type: 'number' },
                    { header: i18n.t('Tên người dùng', { ns: 'legacy', keySeparator: false }), width: 20, type: 'text' },
                    { header: i18n.t('SĐT', { ns: 'legacy', keySeparator: false }), width: 13, type: 'text' },
                    { header: 'Gmail', width: 29, type: 'text' },
                    { header: i18n.t('Trạng thái', { ns: 'legacy', keySeparator: false }), width: 32, type: 'text' },
                ],
                rows.map((u) => [
                    u.stt,
                    u.user_id,
                    u.username,
                    u.tele_number,
                    u.email,
                    u.is_locked
                        ? `${i18n.t('Bị khóa đến', { ns: 'legacy', keySeparator: false })} ${formatDateTime(u.locked_until)}`
                        : i18n.t('Hoạt động', { ns: 'legacy', keySeparator: false }),
                ]),
            );
        } catch (err) {
            setErrorMessage(err.response?.data?.message || 'Xuất Excel thất bại. Vui lòng thử lại.');
        } finally {
            setExporting(false);
        }
    };

    const openLockModal = (user) => {
        setLockTarget(user);
        setLockAmount('');
        setLockUnit('day');
    };

    const stockPermissionOptions = [
        ['view', i18n.t('adminStockPermissions.view')],
        ['approve_ingredients', i18n.t('adminStockPermissions.approve')],
        ['receive', i18n.t('adminStockPermissions.receive')],
        ['issue', i18n.t('adminStockPermissions.issue')],
        ['count', i18n.t('adminStockPermissions.count')],
    ];
    const saveStockPermissions = async () => {
        if (!permissionTarget || busy) return;
        try {
            setBusy(true);
            await axiosInstance.put(`/admin/stocks/staff/${permissionTarget.user_id}/permissions`, { permissions: permissionDraft });
            setUsers(current => current.map(user => user.user_id === permissionTarget.user_id ? { ...user, stock_permissions: permissionDraft } : user));
            setSuccess(i18n.t('adminStockPermissions.saved'));
            setPermissionTarget(null);
        } catch (error) {
            setErrorMessage(error.response?.data?.message || i18n.t('adminStockPermissions.failed'));
        } finally { setBusy(false); }
    };
    const orderTaskPermissionOptions = [
        ['kitchen', i18n.t('Quyền bếp', { ns: 'legacy', keySeparator: false })],
        ['dispatch', i18n.t('Điều phối đơn', { ns: 'legacy', keySeparator: false })],
        ['courier', i18n.t('Người giao hàng', { ns: 'legacy', keySeparator: false })],
    ];
    const saveOrderTaskPermissions = async () => {
        if (!orderPermissionTarget || busy) return;
        try {
            setBusy(true);
            await adminAPI.users.updateOrderTaskPermissions(orderPermissionTarget.user_id, orderPermissionDraft);
            setUsers(current => current.map(user => user.user_id === orderPermissionTarget.user_id ? { ...user, order_task_permissions: orderPermissionDraft } : user));
            setSuccess(i18n.t('Đã lưu quyền tác vụ.', { ns: 'legacy', keySeparator: false }));
            setOrderPermissionTarget(null);
        } catch (error) {
            setErrorMessage(error.response?.data?.message || i18n.t('Không lưu được quyền tác vụ.', { ns: 'legacy', keySeparator: false }));
        } finally { setBusy(false); }
    };

    // Chạy sau khi khóa/mở khóa xong: hiện modal riêng "Đang gửi mail" rồi báo kết quả
    const sendNotificationMail = async (kind, user) => {
        setMailState({
            status: 'sending',
            message: `${i18n.t("Đang gửi email đến", { ns: 'legacy', keySeparator: false })} ${user.email}...`,
        });
        try {
            if (kind === 'lock') {
                await adminAPI.users.sendLockMail(user.user_id);
            } else {
                await adminAPI.users.sendUnlockMail(user.user_id);
            }
            setMailState({ status: 'done', message: i18n.t("Đã gửi email.", { ns: 'legacy', keySeparator: false }) });
        } catch (err) {
            const message = err.response?.data?.message;
            setMailState({
                status: 'error',
                message: message ? i18n.t(message, { ns: 'legacy', keySeparator: false }) : i18n.t("Gửi email thất bại.", { ns: 'legacy', keySeparator: false }),
            });
        }
    };

    const handleConfirmLock = async () => {
        if (!lockTarget || busy) return;

        const amount = Number(lockAmount);
        if (!/^\d+$/.test(lockAmount) || amount < 1 || amount > 36500) {
            setErrorMessage(i18n.t('inputValidation.lockDuration'));
            return;
        }

        try {
            setBusy(true);
            const target = lockTarget;
            await adminAPI.users.lock(target.user_id, amount, lockUnit);
            setSuccess(document.documentElement.lang === 'en'
                ? `Account locked successfully: "${target.username}"`
                : `Đã khóa tài khoản thành công (tài khoản "${target.username}")`);
            setLockTarget(null);
            fetchUsers(currentPage);
            fetchStats();
            sendNotificationMail('lock', target);
        } catch (err) {
            const data = err.response?.data;
            setErrorMessage(data?.message || data?.errors?.amount?.[0] || 'Lỗi khóa tài khoản');
        } finally {
            setBusy(false);
        }
    };

    const handleConfirmUnlock = async () => {
        if (!unlockTarget || busy) return;
        try {
            setBusy(true);
            const target = unlockTarget;
            await adminAPI.users.unlock(target.user_id);
            setSuccess(document.documentElement.lang === 'en'
                ? `Account unlocked successfully: "${target.username}"`
                : `Đã mở khóa tài khoản thành công (tài khoản "${target.username}")`);
            setUnlockTarget(null);
            fetchUsers(currentPage);
            fetchStats();
            sendNotificationMail('unlock', target);
        } catch (err) {
            setErrorMessage(err.response?.data?.message || 'Lỗi mở khóa tài khoản');
        } finally {
            setBusy(false);
        }
    };

    return (
        <AdminPageShell title={i18n.t("Quản lý người dùng", { ns: 'legacy', keySeparator: false })}>
            {/* Thống kê: một hàng */}
            <StatGrid>
                <StatCard label="Tổng người dùng" value={stats.total} icon="fa-users" tone="red" />
                <StatCard label="Đang bị khóa" value={stats.locked} icon="fa-lock" tone="gray" />
            </StatGrid>

            {/* Thanh công cụ */}
            <div className="mb-4 flex flex-wrap items-center gap-3 bg-white rounded-xl border border-gray-100 shadow-sm p-3">
                <div className="flex flex-1 min-w-[260px] gap-2">
                    <div className="relative flex-1">
                        <i className="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                        <input
                            type="text"
                            maxLength={255} value={searchInput}
                            onChange={(e) => setSearchInput(e.target.value)}
                            onKeyDown={handleSearchKeyDown}
                            placeholder={i18n.t("Tìm theo tên, email hoặc SDT, nhấn Enter...", { ns: 'legacy', keySeparator: false })}
                            className="w-full border border-gray-300 rounded pl-9 pr-3 py-2 text-sm focus:outline-none focus:border-red-600"
                        />
                    </div>
                    <button onClick={applySearch} className="px-4 py-2 rounded bg-red-600 text-white font-semibold hover:bg-red-700">{i18n.t("Tìm", { ns: 'legacy', keySeparator: false }) + " "}</button>
                </div>
                <select
                    value={status}
                    onChange={(e) => setStatus(e.target.value)}
                    className="border border-gray-300 rounded px-3 py-2 text-sm bg-white focus:outline-none focus:border-red-600"
                >
                    <option value="">{i18n.t("Mọi trạng thái", { ns: 'legacy', keySeparator: false })}</option>
                    <option value="active">{i18n.t("Đang hoạt động", { ns: 'legacy', keySeparator: false })}</option>
                    <option value="locked">{i18n.t("Đang bị khóa", { ns: 'legacy', keySeparator: false })}</option>
                </select>
                <button
                    onClick={handleExport}
                    disabled={exporting}
                    className="px-4 py-2 rounded bg-blue-600 text-white font-semibold hover:bg-blue-700 disabled:opacity-50"
                >
                    {exporting ? i18n.t("Đang xuất...", { ns: 'legacy', keySeparator: false }) : i18n.t("Xuất Excel", { ns: 'legacy', keySeparator: false })}
                </button>
            </div>

            {/* Bảng + phân trang */}
            <div className="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[800px] table-fixed text-sm">
                        <thead>
                            <tr className="bg-red-600 text-white">
                                <th className="w-[5%] px-3 py-2.5 text-left">STT</th>
                                <th className="w-[8%] px-3 py-2.5 text-left">{i18n.t("ID người dùng", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="w-[15%] px-3 py-2.5 text-left">{i18n.t("Tên người dùng", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="w-[11%] px-3 py-2.5 text-left">{i18n.t("SĐT", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="w-[19%] px-3 py-2.5 text-left">Gmail</th>
                                <th className="w-[19%] px-3 py-2.5 text-left">{i18n.t("Trạng thái", { ns: 'legacy', keySeparator: false })}</th>
                                <th className="w-[10%] px-3 py-2.5 text-left">{i18n.t("Thao tác", { ns: 'legacy', keySeparator: false })}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan={7}><TableLoading /></td>
                                </tr>
                            ) : users.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="px-4 py-8 text-center text-gray-500">{i18n.t("Không tìm thấy người dùng nào", { ns: 'legacy', keySeparator: false }) + " "}</td>
                                </tr>
                            ) : (
                                users.map((user) => (
                                    <tr key={user.user_id} className="border-b last:border-b-0 hover:bg-gray-50">
                                        <td className="px-3 py-1.5 text-gray-500">{user.stt}</td>
                                        <td className="px-3 py-1.5 font-mono text-xs tabular-nums">{user.user_id}</td>
                                        <td className="break-words px-3 py-1.5 font-semibold">{user.username}</td>
                                        <td className="break-words px-3 py-1.5 text-gray-600">{user.tele_number || '—'}</td>
                                        <td className="break-all px-3 py-1.5 text-gray-600">{user.email}</td>
                                        <td className="px-3 py-1.5">
                                            {user.role === 'staff' && <><button onClick={() => { setPermissionTarget(user); setPermissionDraft(user.stock_permissions || []); }} className="mb-1 mr-1 min-h-9 rounded border border-blue-600 px-2 py-1 text-xs font-semibold text-blue-700 hover:bg-blue-50">{i18n.t('adminStockPermissions.button')}</button><button onClick={() => { setOrderPermissionTarget(user); setOrderPermissionDraft(user.order_task_permissions || ['kitchen']); }} className="mb-1 mr-1 min-h-9 rounded border border-purple-600 px-2 py-1 text-xs font-semibold text-purple-700 hover:bg-purple-50">{i18n.t('Quyền tác vụ đơn', { ns: 'legacy', keySeparator: false })}</button></>}
                                            {user.is_locked ? (
                                                <span className="inline-block px-2 py-0.5 text-xs font-semibold rounded bg-red-100 text-red-700">{i18n.t("Bị khóa đến", { ns: 'legacy', keySeparator: false }) + " "}{formatDateTime(user.locked_until)}
                                                </span>
                                            ) : (
                                                <span className="inline-block px-2 py-0.5 text-xs font-semibold rounded bg-green-100 text-green-700">{i18n.t("Hoạt động", { ns: 'legacy', keySeparator: false }) + " "}</span>
                                            )}
                                        </td>
                                        <td className="px-3 py-1.5">
                                            {user.is_locked ? (
                                                <button
                                                    onClick={() => setUnlockTarget(user)}
                                                    className="px-2.5 py-1 rounded border border-green-600 text-green-700 text-xs font-semibold hover:bg-green-600 hover:text-white transition"
                                                >{i18n.t("Mở khóa", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                            ) : (
                                                <button
                                                    onClick={() => openLockModal(user)}
                                                    className="px-2.5 py-1 rounded border border-red-600 text-red-600 text-xs font-semibold hover:bg-red-600 hover:text-white transition"
                                                >{i18n.t("Khóa tài khoản", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                            )}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination currentPage={currentPage} lastPage={lastPage} onChange={fetchUsers} showSinglePage />
            </div>

            {/* Modal khóa tài khoản */}
            <Modal
                isOpen={!!lockTarget}
                title={i18n.t("Khóa tài khoản", { ns: 'legacy', keySeparator: false })}
                onClose={() => !busy && setLockTarget(null)}
                onConfirm={handleConfirmLock}
                confirmText={busy ? i18n.t("Đang xử lý...", { ns: 'legacy', keySeparator: false }) : i18n.t("Khóa", { ns: 'legacy', keySeparator: false })}
                cancelText="Hủy"
            >
                <p className="text-gray-700 mb-4">{i18n.t("Khóa tài khoản", { ns: 'legacy', keySeparator: false }) + " "}<strong>{lockTarget?.username}</strong>{" " + i18n.t("trong bao lâu?", { ns: 'legacy', keySeparator: false }) + " "}</p>
                <div className="flex items-center gap-2">
                    <input
                        type="number"
                        min={1}
                        max={36500} step={1} value={lockAmount}
                        onChange={(e) => setLockAmount(e.target.value)}
                        placeholder={i18n.t("Nhập số", { ns: 'legacy', keySeparator: false })}
                        className={`w-28 border rounded px-3 py-2 focus:outline-none focus:border-red-600 ${NO_SPIN}`}
                    />
                    <div className="inline-flex rounded-lg border-2 border-red-600 overflow-hidden">
                        {UNIT_OPTIONS.map((unit) => (
                            <button
                                key={unit.id}
                                type="button"
                                onClick={() => setLockUnit(unit.id)}
                                className={`px-4 py-2 text-sm font-bold transition ${lockUnit === unit.id ? 'bg-red-600 text-white' : 'bg-white text-red-600 hover:bg-red-50'}`}
                            >
                                {unit.label}
                            </button>
                        ))}
                    </div>
                </div>
                <p className="mt-3 text-xs text-gray-500">{i18n.t("Tối đa 100 năm. Lý do hiển thị cho người dùng: vi phạm chính sách nội quy Nhà hàng.", { ns: 'legacy', keySeparator: false })}</p>
            </Modal>

            {/* Modal mở khóa */}
            <Modal isOpen={!!permissionTarget} title={i18n.t('adminStockPermissions.title')} onClose={() => !busy && setPermissionTarget(null)} onConfirm={saveStockPermissions} confirmText={busy ? i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false }) : i18n.t('adminStockPermissions.save')} cancelText={i18n.t('Hủy', { ns: 'legacy', keySeparator: false })}>
                <p className="mb-3 text-sm text-gray-600">{permissionTarget?.username}</p>
                <div className="space-y-2">{stockPermissionOptions.map(([permission, label]) => <label key={permission} className="flex min-h-11 items-center gap-3 rounded border border-gray-200 px-3 py-2 text-sm text-gray-800"><input type="checkbox" checked={permissionDraft.includes(permission)} onChange={event => setPermissionDraft(current => event.target.checked ? [...current, permission] : current.filter(item => item !== permission))} />{label}</label>)}</div>
            </Modal>

            <Modal isOpen={!!orderPermissionTarget} title={i18n.t('Quyền tác vụ đơn', { ns: 'legacy', keySeparator: false })} onClose={() => !busy && setOrderPermissionTarget(null)} onConfirm={saveOrderTaskPermissions} confirmText={busy ? i18n.t('Đang xử lý...', { ns: 'legacy', keySeparator: false }) : i18n.t('Lưu quyền', { ns: 'legacy', keySeparator: false })} cancelText={i18n.t('Hủy', { ns: 'legacy', keySeparator: false })}>
                <p className="mb-3 text-sm text-gray-600">{orderPermissionTarget?.username}</p>
                <div className="space-y-2">{orderTaskPermissionOptions.map(([permission, label]) => <label key={permission} className="flex min-h-11 items-center gap-3 rounded border border-gray-200 px-3 py-2 text-sm text-gray-800"><input type="checkbox" checked={orderPermissionDraft.includes(permission)} onChange={event => setOrderPermissionDraft(current => event.target.checked ? [...current, permission] : current.filter(item => item !== permission))} />{label}</label>)}</div>
                <p className="mt-3 text-xs text-gray-500">{i18n.t('Admin luôn có đầy đủ quyền; staff cũ mặc định có quyền bếp cho đến khi admin lưu cấu hình riêng.', { ns: 'legacy', keySeparator: false })}</p>
            </Modal>

            {/* Modal mở khóa */}
            <Modal
                isOpen={!!unlockTarget}
                title={i18n.t("Mở khóa tài khoản", { ns: 'legacy', keySeparator: false })}
                onClose={() => !busy && setUnlockTarget(null)}
                onConfirm={handleConfirmUnlock}
                confirmText={busy ? i18n.t("Đang xử lý...", { ns: 'legacy', keySeparator: false }) : i18n.t("Mở khóa", { ns: 'legacy', keySeparator: false })}
                cancelText="Hủy"
            >
                <p className="text-gray-700">{i18n.t("Bạn có chắc muốn mở khóa tài khoản", { ns: 'legacy', keySeparator: false }) + " "}<strong>{unlockTarget?.username}</strong>{" " + i18n.t("không?", { ns: 'legacy', keySeparator: false }) + " "}</p>
            </Modal>

            {/* Modal thành công */}
            <Modal
                isOpen={!!success}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                showHeaderClose
                showFooterClose={false}
                onClose={() => setSuccess(null)}
            >
                <p className="text-gray-700">{success}</p>
            </Modal>

            {/* Modal gửi mail: đang gửi / thành công / thất bại */}
            <Modal
                isOpen={!!mailState}
                title={mailState?.status === 'sending' ? i18n.t("Đang gửi mail", { ns: 'legacy', keySeparator: false }) : mailState?.status === 'error' ? i18n.t("Gửi mail thất bại", { ns: 'legacy', keySeparator: false }) : i18n.t("Gửi mail thành công", { ns: 'legacy', keySeparator: false })}
                showHeaderClose={mailState?.status !== 'sending'}
                showFooterClose={false}
                onClose={() => mailState?.status !== 'sending' && setMailState(null)}
            >
                <div className="flex items-center gap-3">
                    {mailState?.status === 'sending' && (
                        <div className="animate-spin rounded-full h-6 w-6 border-b-2 border-red-600 flex-shrink-0"></div>
                    )}
                    <p className="text-gray-700">{mailState?.message}</p>
                </div>
            </Modal>

            {/* Modal lỗi */}
            <Modal
                isOpen={!!errorMessage}
                title={i18n.t("Thông báo", { ns: 'legacy', keySeparator: false })}
                showHeaderClose
                showFooterClose={false}
                onClose={() => setErrorMessage(null)}
            >
                <p className="text-gray-700">{errorMessage}</p>
            </Modal>
        </AdminPageShell>
    );
};

export default AdminUsersPage;
