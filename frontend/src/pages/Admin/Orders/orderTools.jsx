import i18n from '../../../i18n.js';
import React, { useState, useEffect, useRef } from 'react';

const pad = (n) => String(n).padStart(2, '0');

export const formatDmy = (d) => `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`;
const formatDisplayDate = (value) => {
    const [day, month, year] = value.split('/').map(Number);
    return new Date(year, month - 1, day)
        .toLocaleDateString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN');
};

// Bộ lọc ngày: mode 'day' (nhiều ngày lẻ, dd/mm/yyyy) hoặc 'month' (mm/yyyy)
export const emptyDateFilter = () => ({ mode: 'day', dates: [], month: '' });
export const todayDateFilter = () => ({ mode: 'day', dates: [formatDmy(new Date())], month: '' });

// Đổi bộ lọc ngày thành tham số gửi backend (prefix: '' hoặc 'created_' / 'arrival_')
export const dateFilterToParams = (filter, prefix = '') => {
    if (filter.mode === 'month' && filter.month) return { [`${prefix}month`]: filter.month };
    if (filter.mode === 'day' && filter.dates.length > 0) return { [`${prefix}dates`]: filter.dates.join(',') };
    return {};
};

const WEEKDAYS = ['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'];

export const DateFilter = ({ label, value, onChange, daysOnly = false }) => {
    const [open, setOpen] = useState(false);
    const [view, setView] = useState(() => new Date());
    const ref = useRef(null);

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const year = view.getFullYear();
    const month = view.getMonth();
    const weekdays = document.documentElement.lang === 'en'
        ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']
        : WEEKDAYS;
    const firstOffset = (new Date(year, month, 1).getDay() + 6) % 7; // tuần bắt đầu từ T2
    const daysInMonth = new Date(year, month + 1, 0).getDate();
    const cells = [
        ...Array(firstOffset).fill(null),
        ...Array.from({ length: daysInMonth }, (_, i) => i + 1),
    ];

    // Đổi chế độ thì xóa lựa chọn của chế độ còn lại (ngày và tháng loại trừ nhau)
    const switchMode = (mode) => {
        if (mode !== value.mode) onChange({ mode, dates: [], month: '' });
    };

    const toggleDay = (day) => {
        const key = formatDmy(new Date(year, month, day));
        const dates = value.dates.includes(key)
            ? value.dates.filter((d) => d !== key)
            : [...value.dates, key];
        onChange({ ...value, dates });
    };

    const pickMonth = (m) => {
        const key = `${pad(m + 1)}/${year}`;
        onChange({ ...value, month: value.month === key ? '' : key });
    };

    const move = (delta) => {
        setView(value.mode === 'month'
            ? new Date(year + delta, month, 1)
            : new Date(year, month + delta, 1));
    };

    let summary;
    if (value.mode === 'month') {
        summary = value.month ? `${i18n.t("Tháng", { ns: 'legacy', keySeparator: false })} ${value.month}` : i18n.t("Tất cả", { ns: 'legacy', keySeparator: false });
    } else if (value.dates.length === 0) {
        summary = i18n.t("Tất cả", { ns: 'legacy', keySeparator: false });
    } else if (value.dates.length === 1) {
        summary = formatDisplayDate(value.dates[0]);
    } else {
        summary = document.documentElement.lang === 'en'
            ? `${value.dates.length} dates selected`
            : `${value.dates.length} ngày đã chọn`;
    }

    return (
        <div className="relative" ref={ref}>
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                title={value.mode === 'day' ? value.dates.map(formatDisplayDate).join(', ') : undefined}
                className="flex items-center gap-2 border border-gray-300 rounded px-3 py-2 bg-white text-sm hover:border-red-600"
            >
                <i className="far fa-calendar text-red-600"></i>
                <span className="text-gray-500">{label}:</span>
                <span className="font-semibold text-gray-800">{summary}</span>
            </button>

            {open && (
                <div className="date-filter-panel absolute left-0 top-full mt-2 z-30 w-72 max-w-[calc(100vw-2rem)] bg-white border border-gray-200 rounded-lg shadow-xl p-4">
                    {!daysOnly && <div className="flex items-center gap-2 mb-3 text-sm">
                        <span className="text-gray-600">{i18n.t("Lọc theo:", { ns: 'legacy', keySeparator: false })}</span>
                        <div className="inline-flex rounded border border-red-600 overflow-hidden">
                            {[['day', i18n.t("Ngày", { ns: 'legacy', keySeparator: false })], ['month', i18n.t("Tháng", { ns: 'legacy', keySeparator: false })]].map(([mode, text]) => (
                                <button
                                    key={mode}
                                    type="button"
                                    onClick={() => switchMode(mode)}
                                    className={`px-3 py-1 font-semibold ${value.mode === mode ? 'bg-red-600 text-white' : 'bg-white text-red-600'}`}
                                >
                                    {text}
                                </button>
                            ))}
                        </div>
                    </div>}

                    <div className="flex items-center justify-between mb-2">
                        <button type="button" onClick={() => move(-1)} className="w-8 h-8 rounded hover:bg-gray-100 font-bold">‹</button>
                        <span className="font-semibold text-gray-800">
                            {value.mode === 'month'
                                ? `${i18n.t("Năm", { ns: 'legacy', keySeparator: false })} ${year}`
                                : `${i18n.t("Tháng", { ns: 'legacy', keySeparator: false })} ${month + 1}/${year}`}
                        </span>
                        <button type="button" onClick={() => move(1)} className="w-8 h-8 rounded hover:bg-gray-100 font-bold">›</button>
                    </div>

                    {value.mode === 'day' ? (
                        <>
                            <div className="grid grid-cols-7 gap-1 text-center text-xs text-gray-500 mb-1">
                                {weekdays.map((w) => <div key={w}>{w}</div>)}
                            </div>
                            <div className="grid grid-cols-7 gap-1">
                                {cells.map((day, idx) => {
                                    if (!day) return <div key={`blank-${idx}`} />;
                                    const selected = value.dates.includes(formatDmy(new Date(year, month, day)));
                                    return (
                                        <button
                                            key={day}
                                            type="button"
                                            onClick={() => toggleDay(day)}
                                            className={`h-8 rounded text-sm ${selected ? 'bg-red-600 text-white font-bold' : 'hover:bg-red-50 text-gray-700'}`}
                                        >
                                            {day}
                                        </button>
                                    );
                                })}
                            </div>
                        </>
                    ) : (
                        <div className="grid grid-cols-3 gap-2">
                            {Array.from({ length: 12 }, (_, m) => {
                                const selected = value.month === `${pad(m + 1)}/${year}`;
                                return (
                                    <button
                                        key={m}
                                        type="button"
                                        onClick={() => pickMonth(m)}
                                        className={`py-2 rounded text-sm ${selected ? 'bg-red-600 text-white font-bold' : 'hover:bg-red-50 text-gray-700 border border-gray-200'}`}
                                    >{i18n.t("Tháng", { ns: 'legacy', keySeparator: false }) + " "}{m + 1}
                                    </button>
                                );
                            })}
                        </div>
                    )}

                    <div className="flex justify-between items-center mt-3 pt-3 border-t text-sm">
                        <button
                            type="button"
                            onClick={() => onChange({ ...value, dates: [], month: '' })}
                            className="text-gray-500 hover:text-red-600 font-semibold"
                        >{i18n.t("Xóa chọn", { ns: 'legacy', keySeparator: false }) + " "}</button>
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            className="px-3 py-1 rounded bg-red-600 text-white font-semibold hover:bg-red-700"
                        >
                            {i18n.t("Xong", { ns: 'legacy', keySeparator: false })}
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
};

export const Pagination = ({ currentPage, lastPage, onChange, showSinglePage = false }) => {
    const [input, setInput] = useState(String(currentPage));
    const [invalid, setInvalid] = useState(false);

    useEffect(() => {
        setInput(String(currentPage));
        setInvalid(false);
    }, [currentPage, lastPage]);

    if (lastPage <= 1 && !showSinglePage) return null;

    const goTo = (page) => {
        setInput(String(page));
        setInvalid(false);
        onChange(page);
    };

    const go = (event) => {
        event.preventDefault();
        const page = Number(input);
        if (!/^\d+$/.test(input) || page < 1 || page > lastPage) {
            setInvalid(true);
            return;
        }
        goTo(page);
    };

    return (
        <form onSubmit={go} className="mt-4 border-t px-2 py-4 text-center text-sm">
            <div className="flex flex-wrap items-center justify-center gap-2">
                <label htmlFor="admin-page-number">{i18n.t('inputValidation.page')}</label>
                <div className="flex items-center rounded border border-gray-400 bg-white focus-within:ring-1 focus-within:ring-red-600 dark:border-gray-500 dark:bg-gray-800">
                    <button type="button" aria-label={i18n.t('inputValidation.previousPage')}
                        disabled={currentPage <= 1} onClick={() => goTo(currentPage - 1)}
                        className="flex h-8 w-7 items-center justify-center disabled:opacity-35">
                        <span aria-hidden="true" className="h-3 w-2 bg-red-600 [clip-path:polygon(100%_0,0_50%,100%_100%)] dark:bg-red-400" />
                    </button>
                    <input id="admin-page-number" type="text" inputMode="decimal" value={input}
                        aria-invalid={invalid} aria-describedby={invalid ? 'admin-page-error' : undefined}
                        onChange={(event) => { setInput(event.target.value); setInvalid(false); }}
                        className="h-8 w-12 bg-transparent text-center outline-none" />
                    <button type="button" aria-label={i18n.t('inputValidation.nextPage')}
                        disabled={currentPage >= lastPage} onClick={() => goTo(currentPage + 1)}
                        className="flex h-8 w-7 items-center justify-center disabled:opacity-35">
                        <span aria-hidden="true" className="h-3 w-2 bg-red-600 [clip-path:polygon(0_0,100%_50%,0_100%)] dark:bg-red-400" />
                    </button>
                </div>
                <span>/ {lastPage}</span>
                <button type="submit" className="rounded bg-red-600 px-3 py-1.5 text-white hover:bg-red-700">{i18n.t('inputValidation.go')}</button>
            </div>
            {invalid && <p id="admin-page-error" role="alert" className="mt-2 text-red-700 dark:text-red-400">
                {i18n.t('inputValidation.invalidPage', { max: lastPage })}
            </p>}
        </form>
    );
};

// ===== Xuất Excel =====
export const EXPORT_LIMIT = 2000; // quá số đơn này thì báo trước, không cho xuất

// Lấy toàn bộ đơn khớp bộ lọc (lặp qua các trang, mỗi trang 200 đơn)
export const fetchAllRows = async (fetchPage) => {
    const rows = [];
    let page = 1;
    let lastPage = 1;
    do {
        const res = await fetchPage(page, 200);
        rows.push(...(res.data?.data || []));
        lastPage = res.data?.pagination?.last_page || 1;
        page += 1;
    } while (page <= lastPage);
    return rows;
};

// ===== Xuất XLSX =====
// columns: [{ header, width, type }], type: 'text' | 'number' | 'money' | 'datetime'
const XLSX_FORMATS = {
    text: '@',
    number: '0',
    get money() { return `#,##0 "${i18n.t('đ', { ns: 'legacy', keySeparator: false })}"`; },
    datetime: 'dd/mm/yyyy hh:mm:ss',
};

const toXlsxValue = (value, type) => {
    if (value == null || value === '') return null;
    if (type === 'datetime') {
        const d = new Date(value);
        if (isNaN(d.getTime())) return null;
        // Excel không có múi giờ nên phải bù để hiển thị đúng giờ địa phương
        return new Date(d.getTime() - d.getTimezoneOffset() * 60000);
    }
    if (type === 'number' || type === 'money') {
        const n = Number(value);
        return isNaN(n) ? null : n;
    }
    return String(value);
};

export const downloadXlsx = async (filename, sheetName, columns, rows) => {
    const mod = await import('exceljs');
    const ExcelJS = mod.default || mod;
    const workbook = new ExcelJS.Workbook();
    const sheet = workbook.addWorksheet(sheetName);

    sheet.columns = columns.map((c) => ({ header: c.header, width: c.width || 15 }));
    sheet.getRow(1).font = { bold: true };

    rows.forEach((r) => {
        const row = sheet.addRow(r.map((v, i) => toXlsxValue(v, columns[i].type)));
        columns.forEach((c, i) => {
            row.getCell(i + 1).numFmt = XLSX_FORMATS[c.type] || '@';
        });
    });

    const buffer = await workbook.xlsx.writeBuffer();
    const blob = new Blob([buffer], {
        type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
};
