import { isSupportedEmail } from '../../utils/inputValidation';
import React, { useState, useEffect } from 'react';
import { useAuthContext } from '../../context/AuthContext';
import { ErrorMessage, SuccessMessage, Modal } from '../../components/Shared';
import i18n from '../../i18n';

import { API_BASE_URL } from '../../apiConfig';

// Ảnh nền của trang đăng nhập/đăng ký: muốn đổi ảnh chỉ cần sửa dòng này
const AUTH_BACKGROUND = `${API_BASE_URL}/dishes/00.jpg`;

// Kiểu dùng chung cho nhãn và ô nhập (ô nhập tab Đăng ký thấp hơn để form khỏi dài)
const labelClass = 'block text-xs font-semibold text-white/90 mb-0.5';
const inputBase = 'w-full rounded-lg border border-white/30 bg-white/95 px-3 text-base text-gray-900 placeholder:text-gray-500 focus:outline-none focus:ring-2 focus:ring-red-500';
const loginInputClass = `${inputBase} h-10`;
const regInputClass = `${inputBase} h-9`;

const tabClass = (active) =>
    `flex-1 h-10 rounded-lg text-sm sm:text-base font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70 ${active ? 'bg-red-600 text-white shadow' : 'text-white/80 hover:text-white'}`;

const LoginPage = () => {
    const { login, register, loading, error, setError } = useAuthContext();
    const getInitialTab = () => {
        const params = new URLSearchParams(window.location.search);
        return params.get('tab') === 'register' ? 'register' : 'login';
    };
    const [activeTab, setActiveTab] = useState(getInitialTab);
    const [localError, setLocalError] = useState(null);
    const [successMessage, setSuccessMessage] = useState(null);
    const [lockedMessage, setLockedMessage] = useState(null); // nội dung modal khi tài khoản bị khóa

    // Login Form State
    const [loginData, setLoginData] = useState({ username: '', password: '' });

    // Register Form State
    const [regData, setRegData] = useState({
        username: '',
        email: '',
        phone: '',
        password: '',
        password_confirmation: ''
    });

    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        const err = params.get('error');

        if (err === 'google_auth_failed') {
            setLocalError(i18n.t("Đăng nhập bằng Google thất bại. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
            window.history.replaceState({}, '', window.location.pathname);
        } else if (err === 'facebook_auth_failed') {
            setLocalError(i18n.t("Đăng nhập bằng Facebook thất bại. Vui lòng thử lại.", { ns: 'legacy', keySeparator: false }));
            window.history.replaceState({}, '', window.location.pathname);
        } else if (err === 'facebook_email_required') {
            setLocalError(i18n.t("Vui lòng cấp quyền email khi đăng nhập bằng Facebook.", { ns: 'legacy', keySeparator: false }));
            window.history.replaceState({}, '', window.location.pathname);
        } else if (err === 'account_locked') {
            const until = params.get('until');
            const untilText = until
                ? new Date(until).toLocaleString(i18n.resolvedLanguage === 'en' ? 'en-US' : 'vi-VN', { hour: '2-digit', minute: '2-digit', day: '2-digit', month: '2-digit', year: 'numeric' })
                : '';
            setLockedMessage(untilText
                ? i18n.t('auth.accountLockedUntil', { until: untilText })
                : i18n.t('auth.accountLocked'));
            window.history.replaceState({}, '', window.location.pathname);
        }
    }, []);

    const handleLoginChange = (e) => {
        setLoginData({ ...loginData, [e.target.name]: e.target.value });
    };

    const handleRegChange = (e) => {
        const { name, value } = e.target;

        if (name === 'phone') {
            // Chỉ giữ chữ số, tối đa 10 ký tự
            const digitsOnly = value.replace(/\D/g, '').slice(0, 10);
            setRegData({ ...regData, phone: digitsOnly });
            return;
        }

        setRegData({ ...regData, [name]: value });
    };

    const switchTab = (tab) => {
        setActiveTab(tab);
        setLocalError(null);
        setSuccessMessage(null);
        setError(null);
    };

    const handleLoginSubmit = async (e) => {
        e.preventDefault();
        setLocalError(null);
        setSuccessMessage(null);

        if (!loginData.username || !loginData.password) {
            setLocalError(i18n.t("Vui lòng điền đầy đủ thông tin đăng nhập", { ns: 'legacy', keySeparator: false }));
            return;
        }

        if (loginData.username.includes('@') && !isSupportedEmail(loginData.username)) {
            setLocalError(i18n.t('inputValidation.emailDomain'));
            return;
        }
        const result = await login(loginData.username, loginData.password);
        if (result?.success) {
            const requested = new URLSearchParams(window.location.search).get('returnTo');
            const returnTo = requested?.startsWith('/') && !requested.startsWith('//') ? requested : '/';
            window.location.href = returnTo;
        } else if (result?.code === 'account_locked') {
            setLockedMessage(result.message);
        }
    };

    const handleRegSubmit = async (e) => {
        e.preventDefault();
        setLocalError(null);
        setSuccessMessage(null);

        if (regData.password !== regData.password_confirmation) {
            setLocalError(i18n.t("Mật khẩu xác nhận không khớp. Vui lòng kiểm tra lại!", { ns: 'legacy', keySeparator: false }));
            return;
        }

        if (!isSupportedEmail(regData.email)) {
            setLocalError(i18n.t('inputValidation.emailDomain'));
            return;
        }
        const result = await register(regData);

        if (result?.success) {
            setSuccessMessage(i18n.t("Đăng ký thành công! Chuyển hướng về trang chủ...", { ns: 'legacy', keySeparator: false }));
            setTimeout(() => {
                const requested = new URLSearchParams(window.location.search).get('returnTo');
                const returnTo = requested?.startsWith('/') && !requested.startsWith('//') ? requested : '/';
                window.location.href = returnTo;
            }, 1500);
        }
    };

    return (
        <>
            {/* Ảnh nền phủ kín màn hình (cắt theo khung, không đổi tỷ lệ) + lớp phủ tối */}
            <div
                className="fixed inset-0 z-0 bg-cover bg-center"
                style={{ backgroundImage: `url(${AUTH_BACKGROUND})` }}
            ></div>
            <div
                className="fixed inset-0 z-0"
                style={{ background: 'linear-gradient(to bottom, rgba(0,0,0,0.68), rgba(0,0,0,0.52) 50%, rgba(0,0,0,0.68))' }}
            ></div>

            {/* Vùng nội dung: cao đúng phần còn lại dưới navbar; form căn giữa dọc, chừa khoảng trống phía dưới */}
            <div className="relative z-10 mx-auto flex min-h-[calc(100dvh-4rem)] w-full max-w-7xl items-center justify-center gap-10 px-4 sm:px-6 pb-10 lg:justify-between">

                {/* Bên trái: chỉ hiện từ màn hình lớn */}
                <div className="hidden lg:block max-w-lg text-white drop-shadow-lg">
                    <h1 className="text-5xl font-bold leading-tight">{i18n.t("NHÀ HÀNG HGH", { ns: 'legacy', keySeparator: false })}</h1>
                    <p className="mt-4 text-2xl text-white/90">{i18n.t("Hương vị cơm gia đình thuần túy", { ns: 'legacy', keySeparator: false })}</p>
                </div>

                {/* Bên phải: tấm kính mờ chứa form */}
                <div className="w-full max-w-[440px] rounded-2xl border border-white/20 bg-black/40 p-5 shadow-2xl backdrop-blur-md">
                    <div className="mb-3 flex gap-1 rounded-xl bg-white/10 p-1">
                        <button type="button" className={tabClass(activeTab === 'login')} onClick={() => switchTab('login')}>
                            <i className="fas fa-sign-in-alt"></i>{" " + i18n.t("Đăng nhập", { ns: 'legacy', keySeparator: false }) + " "}</button>
                        <button type="button" className={tabClass(activeTab === 'register')} onClick={() => switchTab('register')}>
                            <i className="fas fa-user-plus"></i>{" " + i18n.t("Đăng ký", { ns: 'legacy', keySeparator: false }) + " "}</button>
                    </div>

                    {(successMessage || error || localError) && (
                        <div className="space-y-1">
                            {successMessage && <SuccessMessage message={successMessage} />}
                            {error && <ErrorMessage message={error} />}
                            {localError && <ErrorMessage message={localError} />}
                        </div>
                    )}

                    {activeTab === 'login' ? (
                        <>
                            <form onSubmit={handleLoginSubmit} className="space-y-2">
                                <div>
                                    <label className={labelClass}>{i18n.t("Tên người dùng / Email (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="text"
                                        name="username"
                                        value={loginData.username}
                                        onChange={handleLoginChange}
                                        required
                                        placeholder={i18n.t("Nhập tên người dùng hoặc email", { ns: 'legacy', keySeparator: false })}
                                        className={loginInputClass}
                                    />
                                </div>

                                <div>
                                    <label className={labelClass}>{i18n.t("Mật khẩu (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="password"
                                        minLength={6}
                                        name="password"
                                        value={loginData.password}
                                        onChange={handleLoginChange}
                                        required
                                        placeholder={i18n.t("Nhập mật khẩu", { ns: 'legacy', keySeparator: false })}
                                        className={loginInputClass}
                                    />
                                </div>

                                <div className="flex justify-end">
                                    <button
                                        type="button"
                                        className="text-sm text-red-300 hover:text-red-200"
                                        onClick={() => window.location.href = '/forgot-password'}
                                    >{i18n.t("Quên mật khẩu?", { ns: 'legacy', keySeparator: false }) + " "}</button>
                                </div>

                                <button
                                    type="submit"
                                    disabled={loading}
                                    className="h-11 w-full rounded-lg bg-red-600 font-bold text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                                >
                                    {loading ? i18n.t("Đang xử lý...", { ns: 'legacy', keySeparator: false }) : i18n.t("Đăng nhập", { ns: 'legacy', keySeparator: false })}
                                </button>
                            </form>

                            <div className="mt-4 flex items-center gap-3 text-xs text-white/70">
                                <span className="h-px flex-1 bg-white/25"></span>{i18n.t("Hoặc đăng nhập với", { ns: 'legacy', keySeparator: false }) + " "}<span className="h-px flex-1 bg-white/25"></span>
                            </div>

                            <div className="mt-3 flex justify-center gap-4">
                                <button
                                    type="button"
                                    aria-label={i18n.t("Đăng nhập bằng Facebook", { ns: 'legacy', keySeparator: false })}
                                    title={i18n.t("Đăng nhập bằng Facebook", { ns: 'legacy', keySeparator: false })}
                                    onClick={() => { window.location.href = '/auth/facebook/redirect'; }}
                                    className="flex h-11 w-11 items-center justify-center rounded-full bg-[#1877f2] text-lg text-white transition hover:opacity-90 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
                                >
                                    <i className="fab fa-facebook-f"></i>
                                </button>
                                <button
                                    type="button"
                                    aria-label={i18n.t("Đăng nhập bằng Google", { ns: 'legacy', keySeparator: false })}
                                    title={i18n.t("Đăng nhập bằng Google", { ns: 'legacy', keySeparator: false })}
                                    onClick={() => { window.location.href = '/auth/google/redirect'; }}
                                    className="flex h-11 w-11 items-center justify-center rounded-full bg-[#db4437] text-lg text-white transition hover:opacity-90 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
                                >
                                    <i className="fab fa-google"></i>
                                </button>
                            </div>

                            <p className="mt-4 text-center text-sm text-white/80">{i18n.t("Chưa có tài khoản?", { ns: 'legacy', keySeparator: false })}{' '}
                                <button type="button" className="font-semibold text-white underline underline-offset-2" onClick={() => switchTab('register')}>{i18n.t("Đăng ký ngay!", { ns: 'legacy', keySeparator: false }) + " "}</button>
                            </p>
                        </>
                    ) : (
                        <>
                            <form onSubmit={handleRegSubmit} className="space-y-2">
                                <div>
                                    <label className={labelClass}>{i18n.t("Tên người dùng (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="text"
                                        name="username"
                                        value={regData.username}
                                        onChange={handleRegChange}
                                        required
                                        maxLength="20"
                                        placeholder={i18n.t("Nhập tên người dùng (tối đa 20 ký tự)", { ns: 'legacy', keySeparator: false })}
                                        className={regInputClass}
                                    />
                                </div>

                                <div>
                                    <label className={labelClass}>Email (*):</label>
                                    <input
                                        type="email"
                                        name="email"
                                        value={regData.email}
                                        onChange={handleRegChange}
                                        required
                                        maxLength="50"
                                        placeholder={i18n.t("ví dụ: a@gmail.com (tối đa 50 ký tự)", { ns: 'legacy', keySeparator: false })}
                                        className={regInputClass}
                                    />
                                </div>

                                <div>
                                    <label className={labelClass}>{i18n.t("Số điện thoại (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="text"
                                        name="phone"
                                        value={regData.phone}
                                        onChange={handleRegChange}
                                        pattern="[0-9]{10}"
                                        inputMode="numeric"
                                        maxLength="10"
                                        placeholder={i18n.t("Nhập số điện thoại (10 số)", { ns: 'legacy', keySeparator: false })}
                                        className={regInputClass}
                                    />
                                </div>

                                <div>
                                    <label className={labelClass}>{i18n.t("Mật khẩu (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="password"
                                        name="password"
                                        minLength={6}
                                        maxLength={20}
                                        value={regData.password}
                                        onChange={handleRegChange}
                                        required
                                        placeholder={i18n.t("Tối thiểu 6 ký tự", { ns: 'legacy', keySeparator: false })}
                                        className={regInputClass}
                                    />
                                </div>

                                <div>
                                    <label className={labelClass}>{i18n.t("Xác nhận mật khẩu (*):", { ns: 'legacy', keySeparator: false })}</label>
                                    <input
                                        type="password"
                                        name="password_confirmation"
                                        minLength={6}
                                        maxLength={20}
                                        value={regData.password_confirmation}
                                        onChange={handleRegChange}
                                        required
                                        placeholder={i18n.t("Nhập lại mật khẩu", { ns: 'legacy', keySeparator: false })}
                                        className={regInputClass}
                                    />
                                </div>

                                <button
                                    type="submit"
                                    disabled={loading}
                                    className="mt-1 h-10 w-full rounded-lg bg-red-600 font-bold text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                                >
                                    {loading ? i18n.t("Đang xử lý...", { ns: 'legacy', keySeparator: false }) : i18n.t("Đăng ký", { ns: 'legacy', keySeparator: false })}
                                </button>
                            </form>

                            <p className="mt-3 text-center text-sm text-white/80">{i18n.t("Đã có tài khoản?", { ns: 'legacy', keySeparator: false })}{' '}
                                <button type="button" className="font-semibold text-white underline underline-offset-2" onClick={() => switchTab('login')}>{i18n.t("Đăng nhập ngay!", { ns: 'legacy', keySeparator: false }) + " "}</button>
                            </p>
                        </>
                    )}
                </div>
            </div>

            <Modal
                isOpen={!!lockedMessage}
                title={i18n.t("Tài khoản bị khóa", { ns: 'legacy', keySeparator: false })}
                onClose={() => setLockedMessage(null)}
                cancelText="Đóng"
            >
                <p className="text-gray-700">{lockedMessage}</p>
            </Modal>
        </>
    );
};

export default LoginPage;
