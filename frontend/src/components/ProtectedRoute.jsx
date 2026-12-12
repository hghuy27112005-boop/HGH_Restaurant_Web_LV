import React from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuthContext } from '../context/AuthContext';
import { Loading } from './Shared';

/**
 * Component để bảo vệ các route chỉ dành cho admin
 * Nếu người dùng không phải admin, redirect về home
 */
const ProtectedRoute = ({ children, requireAdmin = false, requireKitchen = false, requireCourier = false }) => {
    const { user, loading } = useAuthContext();
    const location = useLocation();
    const isCourier = user?.role === 'staff' && (user?.is_courier === true || user?.order_task_permissions?.includes('courier'));

    if (loading) {
        return <Loading />;
    }

    // If not logged in, redirect to login
    if (!user) {
        const returnTo = `${location.pathname}${location.search}${location.hash}`;
        return <Navigate to={`/login?returnTo=${encodeURIComponent(returnTo)}`} replace />;
    }

    // If admin route required but user is not admin or staff
    if (requireAdmin && user.role !== 'admin' && user.role !== 'staff') {
        return <Navigate to="/" replace />;
    }

    if (requireKitchen && user.role !== 'kitchen') {
        return <Navigate to="/" replace />;
    }

    if (requireCourier && !isCourier) {
        return <Navigate to="/" replace />;
    }

    return children;
};

export default ProtectedRoute;
