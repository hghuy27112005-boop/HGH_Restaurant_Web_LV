import i18n from '../i18n.js';
import React, { useState, useEffect, useRef } from 'react';

export const Loading = () => (
    <div className="flex justify-center items-center min-h-screen">
        <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-red-600"></div>
    </div>
);

export const TableLoading = () => (
    <div className="flex justify-center items-center py-12">
        <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-red-600"></div>
    </div>
);

export const ErrorMessage = ({ message, onClose }) => {
    const [showDetails, setShowDetails] = useState(false);
    const isJsonLike = typeof message === 'string' && /[\{\[]/.test(message);

    return (
        <div className="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-4">
            <div className="flex items-start justify-between gap-4">
                <span className="block flex-1">{typeof message === 'string' ? i18n.t(message, { ns: 'legacy', keySeparator: false }) : String(message)}</span>
                <div className="flex items-center gap-2">
                    {isJsonLike && (
                        <button
                            onClick={() => setShowDetails(s => !s)}
                            className="text-sm px-3 py-1 border rounded bg-white"
                        >
                            {showDetails ? i18n.t("Ẩn chi tiết", { ns: 'legacy', keySeparator: false }) : i18n.t("Chi tiết", { ns: 'legacy', keySeparator: false })}
                        </button>
                    )}
                    {onClose && (
                        <button onClick={onClose} className="px-3 py-1">
                            ✕
                        </button>
                    )}
                </div>
            </div>
            {showDetails && (
                <pre className="mt-3 p-3 bg-white text-xs rounded overflow-auto text-left" style={{ maxHeight: 240 }}>
                    {message}
                </pre>
            )}
        </div>
    );
};

export const SuccessMessage = ({ message, onClose }) => (
    <div className="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-4">
        <span className="block">{typeof message === 'string' ? i18n.t(message, { ns: 'legacy', keySeparator: false }) : message}</span>
        {onClose && (
            <button onClick={onClose} className="absolute top-0 bottom-0 right-0 px-4 py-3">
                ✕
            </button>
        )}
    </div>
);

export const WarningMessage = ({ message, onClose }) => (
    <div className="bg-yellow-100 border border-yellow-400 text-yellow-700 px-4 py-3 rounded relative mb-4">
        <span className="block">{typeof message === 'string' ? i18n.t(message, { ns: 'legacy', keySeparator: false }) : message}</span>
        {onClose && (
            <button onClick={onClose} className="absolute top-0 bottom-0 right-0 px-4 py-3">
                ✕
            </button>
        )}
    </div>
);

let modalOpenCount = 0;

const translateModalContent = (node) => {
    if (typeof node === 'string') return i18n.t(node, { ns: 'legacy', keySeparator: false });
    if (Array.isArray(node)) return React.Children.map(node, translateModalContent);
    if (React.isValidElement(node) && node.props.children !== undefined) {
        return React.cloneElement(node, undefined, translateModalContent(node.props.children));
    }
    return node;
};

export const Modal = ({ isOpen, title, titleClassName = '', className = '', children, onClose, onConfirm, confirmText = 'Xác nhận', cancelText = 'Đóng', onSecondary, secondaryText = 'Quay lại', secondaryClassName = '', onTertiary, tertiaryText = 'Quay lại', tertiaryClassName = '', showHeaderClose = false, showFooterClose = true, confirmDisabled = false, footerStart = null, footerAlign = 'end', dialogLabel, zIndexOverride = null }) => {
    const [zIndex, setZIndex] = useState(50);
    const mouseDownOnBackdrop = useRef(false);

    useEffect(() => {
        if (!isOpen) return undefined;
        modalOpenCount += 1;
        setZIndex(50 + modalOpenCount);
        return () => {
            modalOpenCount -= 1;
        };
    }, [isOpen]);

    if (!isOpen) return null;

    // Chỉ đóng khi cả mousedown và mouseup đều rơi đúng trên backdrop —
    // tránh đóng nhầm khi kéo chuột bôi đen text trong modal rồi thả ra ngoài.
    const handleBackdropMouseDown = (e) => {
        mouseDownOnBackdrop.current = e.target === e.currentTarget;
    };

    const handleBackdropMouseUp = (e) => {
        if (mouseDownOnBackdrop.current && e.target === e.currentTarget) {
            onClose?.();
        }
        mouseDownOnBackdrop.current = false;
    };

    return (
        <div
            className="page-modal-backdrop fixed inset-0 flex items-center justify-center"
            style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)', zIndex: zIndexOverride ?? zIndex }}
            onMouseDown={handleBackdropMouseDown}
            onMouseUp={handleBackdropMouseUp}
        >
            <div role={dialogLabel ? 'dialog' : undefined} aria-modal={dialogLabel ? true : undefined} aria-label={dialogLabel} className={`page-modal-panel bg-white rounded-lg shadow-lg p-6 w-full mx-4 flex flex-col max-h-[90dvh] ${className || 'max-w-md'}`}>
                <h2 className={`-mx-6 -mt-6 mb-4 flex shrink-0 items-center justify-between gap-4 rounded-t-lg bg-red-600 px-6 py-4 text-xl font-bold ${titleClassName} text-white`}>
                    <span>{i18n.t(title, { ns: 'legacy', keySeparator: false })}</span>
                    {showHeaderClose && (
                        <button type="button" onClick={onClose} aria-label={i18n.t("Đóng", { ns: 'legacy', keySeparator: false })} className="page-modal-close text-2xl leading-none text-white hover:text-red-100" style={{ background: 'transparent', border: 0, color: '#fff', padding: '4px 8px', minHeight: 40 }}>
                            ×
                        </button>
                    )}
                </h2>
                <div className="page-modal-body mb-6 min-h-0 flex-1 overflow-y-auto">{translateModalContent(children)}</div>
                <div className={`page-modal-footer flex flex-wrap shrink-0 gap-2 ${footerAlign === 'start' ? 'justify-start' : 'justify-end'}`}>
                    {footerStart && <div className="mr-auto flex items-center">{footerStart}</div>}
                    {onSecondary && (
                        <button
                            onClick={onSecondary}
                            className={`px-4 py-2 rounded border border-gray-300 hover:bg-gray-100 ${secondaryClassName}`}
                        >
                            {i18n.t(secondaryText, { ns: 'legacy', keySeparator: false })}
                        </button>
                    )}
                    {onTertiary && (
                        <button
                            onClick={onTertiary}
                            className={`px-4 py-2 rounded border border-gray-300 hover:bg-gray-100 ${tertiaryClassName}`}
                        >
                            {i18n.t(tertiaryText, { ns: 'legacy', keySeparator: false })}
                        </button>
                    )}
                    <div className="page-modal-primary-actions flex min-w-0 items-center justify-end gap-2">
                    {showFooterClose && (
                        <button
                            onClick={onClose}
                            className="rounded bg-red-600 px-4 py-2 text-white hover:bg-red-700"
                        >
                            {i18n.t(cancelText, { ns: 'legacy', keySeparator: false })}
                        </button>
                    )}
                    {onConfirm && (
                        <button
                            onClick={onConfirm}
                            disabled={confirmDisabled}
                            className="px-4 py-2 rounded bg-red-600 text-white hover:bg-red-700 disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:bg-red-600"
                        >
                            {i18n.t(confirmText, { ns: 'legacy', keySeparator: false })}
                        </button>
                    )}
                    </div>
                </div>
            </div>
        </div>
    );
};

export const Button = ({ variant = 'primary', size = 'md', children, disabled, ...props }) => {
    const baseClass = 'font-semibold rounded transition-colors duration-200';
    const variants = {
        primary: 'bg-red-600 text-white hover:bg-red-700 disabled:bg-gray-400',
        secondary: 'bg-gray-200 text-gray-800 hover:bg-gray-300 disabled:bg-gray-100',
        danger: 'bg-red-600 text-white hover:bg-red-700 disabled:bg-gray-400',
        success: 'bg-green-600 text-white hover:bg-green-700 disabled:bg-gray-400',
    };
    const sizes = {
        sm: 'px-3 py-1 text-sm',
        md: 'px-4 py-2',
        lg: 'px-6 py-3 text-lg',
    };

    return (
        <button
            className={`${baseClass} ${variants[variant]} ${sizes[size]} disabled:cursor-not-allowed`}
            disabled={disabled}
            {...props}
        >
            {children}
        </button>
    );
};

export const Card = ({ title, children, footer, className = '' }) => (
    <div className={`bg-white rounded-2xl border border-gray-100 shadow-sm p-4 sm:p-6 ${className}`}>
        {title && <h3 className="text-lg font-semibold mb-4">{title}</h3>}
        {children}
        {footer && <div className="mt-4 pt-4 border-t">{footer}</div>}
    </div>
);

export const Badge = ({ variant = 'default', children }) => {
    const variants = {
        default: 'bg-gray-200 text-gray-800',
        success: 'bg-green-200 text-green-800',
        danger: 'bg-red-200 text-red-800',
        warning: 'bg-yellow-200 text-yellow-800',
        info: 'bg-blue-200 text-blue-800',
    };

    return (
        <span className={`inline-block px-3 py-1 rounded-full text-sm font-semibold ${variants[variant]}`}>
            {children}
        </span>
    );
};

export const CountdownTimer = ({ targetTime }) => {
    const [remaining, setRemaining] = useState(0);

    useEffect(() => {
        const target = new Date(targetTime).getTime();

        const tick = () => {
            const diff = Math.max(0, Math.floor((target - Date.now()) / 1000));
            setRemaining(diff);
        };

        tick();
        const interval = setInterval(tick, 1000);
        return () => clearInterval(interval);
    }, [targetTime]);

    if (remaining <= 0) {
        return <span className="text-sm font-semibold text-green-600">{i18n.t("Sắp hoàn tất...", { ns: 'legacy', keySeparator: false })}</span>;
    }

    const minutes = Math.floor(remaining / 60);
    const seconds = remaining % 60;

    return (
        <span className="text-sm font-bold text-blue-700">
            {String(minutes).padStart(2, '0')}:{String(seconds).padStart(2, '0')}
        </span>
    );
};

export const ShippingProgressBar = ({ startTime, endTime }) => {
    const [percent, setPercent] = useState(0);

    useEffect(() => {
        const start = new Date(startTime).getTime();
        const end = new Date(endTime).getTime();
        const total = end - start;

        const tick = () => {
            const now = Date.now();
            const elapsed = now - start;
            const pct = total > 0 ? Math.min(100, Math.max(0, (elapsed / total) * 100)) : 100;
            setPercent(pct);
        };

        tick();
        const interval = setInterval(tick, 1000);
        return () => clearInterval(interval);
    }, [startTime, endTime]);

    return (
        <div className="w-full pt-5">
            <div className="relative">
                {/* Xe chạy trần ngay phía trên thanh, không có nền tròn */}
                <img
                    src="/delivery_icon.ico"
                    alt={i18n.t("Đang giao", { ns: 'legacy', keySeparator: false })}
                    className="absolute -top-6 w-6 h-6 transition-all duration-1000 ease-linear"
                    style={{ left: `calc(${percent}% * 0.92)`, transform: 'translateX(-50%)' }}
                />

                {/* Thanh tiến trình */}
                <div className="relative h-2 bg-white border border-gray-300 rounded-full overflow-hidden mr-6">
                    <div
                        className="h-full bg-blue-500 rounded-full transition-all duration-1000 ease-linear"
                        style={{ width: `${percent}%` }}
                    />
                </div>

                {/* Icon nhà ở cuối thanh (điểm đến), dạng tròn nền xanh, nằm gọn trong lề phải */}
                <div className="absolute top-1/2 right-0 flex items-center justify-center w-5 h-5 bg-blue-600 rounded-full shadow -translate-y-1/2">
                    <i className="fas fa-house text-white text-[10px]"></i>
                </div>
            </div>
        </div>
    );
};

export const EmptyState = ({ icon = '📭', title, description, action }) => (
    <div className="flex flex-col items-center justify-center py-12">
        <div className="text-6xl mb-4">{icon}</div>
        <h3 className="text-xl font-semibold mb-2">{title}</h3>
        <p className="text-gray-500 mb-4">{description}</p>
        {action && <div>{action}</div>}
    </div>
);
