import i18n from '../../i18n.js';
import React, { lazy, Suspense, useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { adminAPI } from '../../services/api';
import { Loading, ErrorMessage } from '../../components/Shared';
import { AdminPageShell, StatGrid, StatCard } from '../../components/AdminUI';
import CollapsibleSection from '../../components/CollapsibleSection';
import { fmtMoney, extractError } from './DashboardSections/helpers';

const MetricSection = lazy(() => import('./DashboardSections/MetricSection'));
const DishRankingSection = lazy(() => import('./DashboardSections/DishRankingSection'));
const PeakHoursSection = lazy(() => import('./DashboardSections/PeakHoursSection'));
const TopUsersSection = lazy(() => import('./DashboardSections/TopUsersSection'));
const HolidaysSection = lazy(() => import('./DashboardSections/HolidaysSection'));
const GrossProfitWaterfallSection = lazy(() => import('./DashboardSections/GrossProfitWaterfallSection'));
const DishProposalVoteSection = lazy(() => import('./DashboardSections/DishProposalVoteSection'));

// Keep each loading boundary inside its section so opening one panel never hides the page.
const DashboardSection = ({ children, ...props }) => (
    <CollapsibleSection {...props}>
        {({ open }) => (
            <Suspense fallback={<Loading />}>
                {typeof children === 'function' ? children({ open }) : children}
            </Suspense>
        )}
    </CollapsibleSection>
);

const AdminDashboardPage = () => {
    const { t } = useTranslation();
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [summary, setSummary] = useState(null);

    useEffect(() => {
        let cancelled = false;
        (async () => {
            try {
                const response = await adminAPI.dashboard.summary();
                if (!cancelled) setSummary(response?.data?.data || null);
            } catch (err) {
                if (!cancelled) setError(extractError(err, i18n.t('Lỗi tải dashboard', { ns: 'legacy', keySeparator: false })));
            } finally {
                if (!cancelled) setLoading(false);
            }
        })();
        return () => { cancelled = true; };
    }, []);

    const loadingValue = (
        <span role="status" aria-label={t('dashboardMetrics.summaryLoading')} className="inline-flex h-7 w-24 animate-pulse rounded bg-gray-200 dark:bg-gray-700 motion-reduce:animate-none">
            <span className="sr-only">{t('dashboardMetrics.summaryLoading')}</span>
        </span>
    );

    const monthlyProfit = summary?.completed_month_gross_profit_average;
    return (
        <AdminPageShell title={t('navigation.dashboard')}>
            {error && <ErrorMessage message={error} onClose={() => setError(null)} />}

            <StatGrid>
                <StatCard label={t('dashboardMetrics.ytdGrossProfit')} value={loading ? loadingValue : summary ? fmtMoney(summary.ytd_gross_profit) : '—'} icon="fa-sack-dollar" tone="green" />
                <StatCard label={t('dashboardMetrics.ytdCompletedOrders')} value={loading ? loadingValue : summary ? Number(summary.total_orders || 0).toLocaleString(document.documentElement.lang === 'en' ? 'en-US' : 'vi-VN') : '—'} icon="fa-receipt" tone="purple" />
                <StatCard label={t('dashboardMetrics.monthlyAverageGrossProfit')} value={loading ? loadingValue : !summary ? '—' : monthlyProfit == null ? t('dashboardMetrics.noData') : fmtMoney(monthlyProfit)} icon="fa-chart-column" tone="blue" />
            </StatGrid>

            <DashboardSection title={t('dashboardMetrics.grossProfit')} icon="fa-chart-line">
                <MetricSection metric="gross_profit" />
            </DashboardSection>

            <DashboardSection title={t('dashboardMetrics.waterfallTitle')} icon="fa-chart-column">
                <GrossProfitWaterfallSection />
            </DashboardSection>

            <DashboardSection title={t('dashboardMetrics.completedOrders')} icon="fa-receipt">
                <MetricSection metric="orders" />
            </DashboardSection>

            <DashboardSection title={t('dashboardMetrics.dishPerformanceTitle')} icon="fa-utensils">
                <DishRankingSection />
            </DashboardSection>

            <DashboardSection title={i18n.t('Khung giờ cao điểm', { ns: 'legacy', keySeparator: false })} icon="fa-clock">
                <PeakHoursSection />
            </DashboardSection>

            <DashboardSection title={t('dashboardMetrics.holidaysTitle')} icon="fa-calendar-days">
                <HolidaysSection />
            </DashboardSection>

            <DashboardSection title={t('dashboardMetrics.topUsersTitle')} icon="fa-ranking-star">
                <TopUsersSection />
            </DashboardSection>

            <DashboardSection title={t('dishCommunity.voteTitle')} icon="fa-check-to-slot">
                {({ open }) => <DishProposalVoteSection active={open} />}
            </DashboardSection>
        </AdminPageShell>
    );
};

export default AdminDashboardPage;
