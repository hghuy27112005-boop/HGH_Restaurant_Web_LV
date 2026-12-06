import { formatCurrency } from '../../utils/formatCurrency.js';
import i18n from '../../i18n.js';
import React, { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { dishAPI } from '../../services/api';
import { Link } from 'react-router-dom';
import Footer from '../../components/Footer';
import { useAuthContext } from '../../context/AuthContext';
import { translateDishName } from '../../dishTranslations';
import { RestaurantImage, useRestaurantGallery } from '../../components/RestaurantGallery';

import { API_BASE_URL } from '../../apiConfig';

// Ảnh nền của trang chủ: muốn đổi ảnh chỉ cần sửa dòng này
const HOME_BACKGROUND = `${API_BASE_URL}/dishes/00.jpg`;

// Tấm kính mờ dùng chung cho các vùng "nổi" trên nền (Giới thiệu, Bestsellers)
const glassPanel = 'rounded-2xl border border-white/20 bg-black/40 shadow-2xl backdrop-blur-md';

export default function HomeApp() {
    const { t } = useTranslation();
    const gallery = useRestaurantGallery({ photosOnly: true });
    const [activePhotoIndex, setActivePhotoIndex] = useState(0);
    const [highlights, setHighlights] = useState([]);
    const { user, isAuthenticated } = useAuthContext();
    const isAdmin = isAuthenticated && user?.role === 'admin';

    useEffect(() => {
        const photos = gallery.data.photos;
        if (photos.length < 2) return undefined;
        const timer = window.setInterval(() => setActivePhotoIndex((index) => (index + 1) % photos.length), 30000);
        return () => window.clearInterval(timer);
    }, [gallery.data.photos]);

    useEffect(() => {
        if (activePhotoIndex >= gallery.data.photos.length) setActivePhotoIndex(0);
    }, [activePhotoIndex, gallery.data.photos.length]);

    useEffect(() => {
        const fetchHighlights = async () => {
            try {
                const response = await dishAPI.getAll();
                const items = response.data?.data || response.data || [];
                // Lọc những món có is_bestseller == 1 (hoặc true)
                const bestsellers = items.filter(dish => dish.is_bestseller == 1 || dish.is_bestseller === true);
                setHighlights(bestsellers.slice(0, 8)); // Lấy tối đa 8 món nổi bật
            } catch (error) {
                console.error("Failed to fetch highlights", error);
            }
        };
        fetchHighlights();
    }, []);

    return (
        <>
            {/* Ảnh nền phủ kín màn hình (cắt theo khung, không đổi tỷ lệ) + lớp phủ tối, đứng yên khi cuộn trang */}
            <div
                className="fixed inset-0 z-0 bg-cover bg-center"
                style={{ backgroundImage: `url(${HOME_BACKGROUND})` }}
            ></div>
            <div
                className="fixed inset-0 z-0"
                style={{ background: 'linear-gradient(to bottom, rgba(0,0,0,0.68), rgba(0,0,0,0.52) 50%, rgba(0,0,0,0.68))' }}
            ></div>

            <div className="relative z-10 text-white">
                {/* Phần đầu trang: chiếm đúng phần màn hình còn lại dưới navbar */}
                <section className="mx-auto flex min-h-[calc(100dvh-4rem)] w-full max-w-7xl items-center px-4 sm:px-6 pb-10">
                    <div className="mx-auto max-w-lg text-center drop-shadow-lg lg:mx-0 lg:text-left">
                        <h1 className="text-4xl sm:text-5xl font-bold leading-tight">{t('common.restaurantName')}</h1>
                        <p className="mt-4 text-xl sm:text-2xl text-white/90">{t('common.homeTagline')}</p>
                        {!isAdmin && (
                            <Link
                                to="/menu"
                                className="mt-6 inline-block rounded-full bg-red-600 px-6 py-2.5 font-semibold text-white transition hover:bg-red-700"
                            >
                                {t('common.viewMenu')}
                            </Link>
                        )}
                    </div>
                </section>

                <section className="mx-auto w-full max-w-6xl px-4 pb-10 sm:px-6" aria-label={t('restaurant.homeBanner')}>
                    {gallery.loading ? <p className="text-center text-sm text-white/80" role="status">{t('restaurant.loading')}</p>
                        : gallery.error ? <p className="text-center text-sm text-white/80" role="alert">{t('restaurant.loadError')}</p>
                            : gallery.data.photos.length > 0 ? <div className="relative overflow-hidden rounded-xl border-[3px] border-white bg-black/30 p-1 shadow-xl sm:rounded-2xl sm:border-[4.5px] sm:p-1.5">
                                <RestaurantImage photo={gallery.data.photos[activePhotoIndex]} className="h-56 rounded-lg sm:h-80 lg:h-[26rem]" />
                                <div className="absolute inset-x-2 bottom-2 flex justify-end gap-2 sm:inset-x-4 sm:bottom-4">
                                    <button type="button" aria-label={t('restaurant.previous')} onClick={() => setActivePhotoIndex((index) => (index - 1 + gallery.data.photos.length) % gallery.data.photos.length)} className="flex h-10 w-10 items-center justify-center rounded-full border border-white/70 bg-black/60 text-white hover:bg-black/80">‹</button>
                                    <button type="button" aria-label={t('restaurant.next')} onClick={() => setActivePhotoIndex((index) => (index + 1) % gallery.data.photos.length)} className="flex h-10 w-10 items-center justify-center rounded-full border border-white/70 bg-black/60 text-white hover:bg-black/80">›</button>
                                </div>
                                {gallery.data.photos.length > 1 && <div className="absolute right-4 top-4 rounded-full bg-black/60 px-3 py-1 text-xs text-white">{activePhotoIndex + 1} / {gallery.data.photos.length}</div>}
                            </div> : <div className="flex h-40 items-center justify-center rounded-xl border border-dashed border-white/50 bg-black/20 text-sm text-white/80">{t('restaurant.empty')}</div>}
                </section>

                <div className="mx-auto w-full max-w-6xl space-y-10 px-4 pb-12 sm:space-y-14 sm:px-6">
                    {/* Giới thiệu (chỉ còn phần chữ) */}
                    <section className={`${glassPanel} mx-auto max-w-4xl p-6 sm:p-10`}>
                        <h2 className="mb-6 inline-block border-b-4 border-red-600 pb-1 text-2xl font-bold text-white sm:text-3xl">
                            {t('common.aboutRestaurant')}
                        </h2>
                        <div className="space-y-4 text-base leading-relaxed text-white/90 sm:text-lg">
                            <p>{i18n.t("Tọa lạc tại trung tâm TP. Cần Thơ, Nhà hàng HGH là điểm đến lý tưởng cho những ai yêu thích hương vị cơm gia đình thuần túy.", { ns: 'legacy', keySeparator: false }) + " "}</p>
                            <p>{i18n.t("Chúng tôi tự hào mang đến những món ăn không chỉ ngon miệng mà còn đảm bảo vệ sinh, được chế biến từ nguồn nguyên liệu tươi sạch đặc trưng của vùng sông nước miền Tây.", { ns: 'legacy', keySeparator: false }) + " "}</p>
                            <p>{i18n.t("Với không gian ấm cúng và đội ngũ nhân viên nhiệt tình, HGH mong muốn mỗi bữa ăn của quý khách đều mang lại cảm giác thân thuộc như tại chính ngôi nhà của mình.", { ns: 'legacy', keySeparator: false }) + " "}</p>
                        </div>
                    </section>

                    {/* Bestsellers */}
                    <section className={`${glassPanel} p-4 sm:p-8`}>
                        <h2 className="mb-6 flex items-center gap-2 border-l-4 border-red-600 pl-4 text-2xl font-bold text-white">
                            <i className="fas fa-star text-yellow-400"></i>
                            {i18n.t("Món bán chạy", { ns: 'legacy', keySeparator: false })}
                        </h2>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 sm:gap-6 lg:grid-cols-4">
                            {highlights.map((dish) => (
                                <div
                                    key={dish.dish_id || dish.id}
                                    className="rounded-2xl bg-white p-3 shadow-lg"
                                >
                                    <img
                                        src={dish.image_url}
                                        className="h-40 w-full rounded-xl object-cover sm:h-44"
                                        alt={translateDishName(dish)}
                                    />
                                    <div className="px-1 pb-1 pt-3 text-center">
                                        <h3 className="text-lg font-semibold text-gray-800">{translateDishName(dish)}</h3>
                                        <p className="mt-1 text-xl font-bold text-red-600">
                                            {formatCurrency(Number(dish.price))}</p>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                </div>

                <Footer />
            </div>
        </>
    );
}
