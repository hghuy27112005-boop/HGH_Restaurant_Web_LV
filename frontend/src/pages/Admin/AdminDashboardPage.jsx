import i18n from '../../i18n.js';
import React, { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../services/api';
import { Loading, ErrorMessage } from '../../components/Shared';
import { AdminPageShell, StatGrid, StatCard } from '../../components/AdminUI';
import CollapsibleSection from '../../components/CollapsibleSection';
import MetricSection from './DashboardSections/MetricSection';
import DishRankingSection from './DashboardSections/DishRankingSection';
import PeakHoursSection from './DashboardSections/PeakHoursSection';
import TopUsersSection from './DashboardSections/TopUsersSection';
import HolidaysSection from './DashboardSections/HolidaysSection';
import GrossProfitWaterfallSection from './DashboardSections/GrossProfitWaterfallSection';
import { fmtMoney, extractError } from './DashboardSections/helpers';
import DishProposalVoteSection from './DashboardSections/DishProposalVoteSection';

const AdminDashboardPage = () => {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [summary, setSummary] = useState(null);

    useEffect(() => {
        (async () => {
            try {
                const response = await adminAPI.dashboard.summary();
                setSummary(response?.data?.data || null);
            } catch (err) {
                setError(extractError(err, i18n.t('Lỗi tải dashboard', { ns: 'legacy', keySeparator: false })));
            } finally {
                setLoading(false);
            }
        })();
    }, []);

    if (loading) return <Loading />;

    const monthlyProfit = summary?.completed_month_gross_profit_average;
    return (
        <AdminPageShell title={t('navigation.dashboard')}>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}

            <StatGrid>
                <StatCard label={t('dashboardMetrics.ytdGrossProfit')} value={fmtMoney(summary?.ytd_gross_profit)} icon="fa-sack-dollar" tone="green" />
                <StatCard label={t('dashboardMetrics.ytdCompletedOrders')} value={Number(summary?.total_orders || 0).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN')} icon="fa-receipt" tone="purple" />
                <StatCard label={t('dashboardMetrics.monthlyAverageGrossProfit')} value={monthlyProfit == null ? t('dashboardMetrics.noData') : fmtMoney(monthlyProfit)} icon="fa-chart-column" tone="blue" />
            </StatGrid>

            <CollapsibleSection title={t('dashboardMetrics.grossProfit')} icon="fa-chart-line">
                <MetricSection metric="gross_profit" />
            </CollapsibleSection>

            <CollapsibleSection title={t('dashboardMetrics.waterfallTitle')} icon="fa-chart-column">
                <GrossProfitWaterfallSection />
            </CollapsibleSection>

            <CollapsibleSection title={t('dashboardMetrics.completedOrders')} icon="fa-receipt">
                <MetricSection metric="orders" />
            </CollapsibleSection>

            <CollapsibleSection title={t('dashboardMetrics.dishPerformanceTitle')} icon="fa-utensils">
                <DishRankingSection />
            </CollapsibleSection>

            <CollapsibleSection title={i18n.t('Khung giờ cao điểm', { ns: 'legacy', keySeparator: false })} icon="fa-clock">
                <PeakHoursSection />
            </CollapsibleSection>

            <CollapsibleSection title={t('dashboardMetrics.holidaysTitle')} icon="fa-calendar-days">
                <HolidaysSection />
            </CollapsibleSection>

            <CollapsibleSection title={t('dashboardMetrics.topUsersTitle')} icon="fa-ranking-star">
                <TopUsersSection />
            </CollapsibleSection>

            <DishProposalVoteSection />
        </AdminPageShell>
    );
};

export default AdminDashboardPage;
