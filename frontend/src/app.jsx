import './bootstrap';
import './css/app.css';
import './i18n';
import React from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom';
import { AuthProvider } from './context/AuthContext';
import Layout from './components/Layout';
import LocaleAwarePage from './components/LocaleAwarePage';
import ProtectedRoute from './components/ProtectedRoute';
import RejectionResultPage from './pages/Payment/RejectionResultPage';
import PaymentResultPage from './pages/Payment/PaymentResultPage';
import ScrollToTop from './components/ScrollToTop';

// Pages
import HomeApp from './pages/Home/HomeApp';
import LoginPage from './pages/Auth/LoginPage';
import ForgotPasswordPage from './pages/Auth/ForgotPasswordPage';
import MenuPage from './pages/Menu/MenuPage';
import CustomerUpdatesPage from './pages/Customer/CustomerUpdatesPage';
import DishDetailPage from './pages/Menu/DishDetailPage';
import ProfilePage from './pages/User/ProfilePage';
import CustomerRefundsPage from './pages/Refund/CustomerRefundsPage';
import BookingsPage from './pages/Booking/BookingsPage';
import OrdersPage from './pages/Order/OrdersPage';
import RatingPage from './pages/Rating/RatingPage';
import DeliveriesPage from './pages/Delivery/DeliveriesPage';
import CourierDeliveriesPage from './pages/Delivery/CourierDeliveriesPage';
import CartLayout, { CartIndex } from './pages/Cart/CartLayout';
import ProfileLayout from './pages/User/ProfileLayout';
import AdminRestaurantPage from './pages/Admin/AdminRestaurantPage';
import AdminUsersPage from './pages/Admin/AdminUsersPage';
import AdminStockPage from './pages/Admin/AdminStockPage';
import AdminDeliveriesTab from './pages/Admin/Orders/AdminDeliveriesTab';
import AdminBookingsTab from './pages/Admin/Orders/AdminBookingsTab';
import AdminRefundsTab from './pages/Admin/Orders/AdminRefundsTab';
import AdminTransferQueue from './pages/Admin/Orders/AdminTransferQueue';
import AdminDashboardPage from './pages/Admin/AdminDashboardPage';
import AdminMenuManagement from './pages/Admin/AdminMenuManagement';
import AdminSaleOffPage from './pages/Admin/AdminSaleOffPage';
import AdminOrdersLayout from './pages/Admin/Orders/AdminOrdersLayout';
import AdminStaffInteractionPage from './pages/Admin/AdminStaffInteractionPage';
import KitchenPortalPage from './pages/Kitchen/KitchenPortalPage';


(function handleGoogleAuthRedirect() {
  // Token nằm trong URL fragment (#), không được gửi lên server hay header Referer
  const params = new URLSearchParams(window.location.hash.slice(1));
  const googleToken = params.get('google_token');
  const googleUserPayload = params.get('google_user');

  if (googleToken && googleUserPayload) {
    try {
      const userData = JSON.parse(atob(googleUserPayload));
      sessionStorage.setItem('auth_token', googleToken);
      sessionStorage.setItem('user', JSON.stringify(userData));
    } catch (e) {
      console.error('Lỗi xử lý đăng nhập Google:', e);
    } finally {
      // Xoá query string khỏi URL, tránh bị lưu lại lần nữa khi F5/share link
      window.history.replaceState({}, '', window.location.pathname);
    }
  }
})();

// Main App Component with Router
function App() {
  return (
    <BrowserRouter>
      <ScrollToTop />
      <AuthProvider>
          <Layout>
            <Routes>
              {/* Home */}
              <Route path="/" element={<LocaleAwarePage><HomeApp /></LocaleAwarePage>} />

              {/* Auth */}
              <Route path="/login" element={<LocaleAwarePage><LoginPage /></LocaleAwarePage>} />
              <Route path="/forgot-password" element={<LocaleAwarePage><ForgotPasswordPage /></LocaleAwarePage>} />

              {/* Menu */}
              <Route path="/menu" element={<LocaleAwarePage><MenuPage /></LocaleAwarePage>} />
              <Route path="/updates" element={<ProtectedRoute><LocaleAwarePage><CustomerUpdatesPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/dish-details/:id?" element={<ProtectedRoute><LocaleAwarePage><DishDetailPage /></LocaleAwarePage></ProtectedRoute>} />

              {/* User Routes: Trang cá nhân + Lịch sử giao dịch + Đánh giá món ăn */}
              <Route path="/profile" element={<ProtectedRoute><LocaleAwarePage><ProfileLayout /></LocaleAwarePage></ProtectedRoute>}>
                <Route index element={<LocaleAwarePage><ProfilePage /></LocaleAwarePage>} />
                <Route path="orders" element={<LocaleAwarePage><OrdersPage /></LocaleAwarePage>} />
                <Route path="refunds" element={<LocaleAwarePage><CustomerRefundsPage /></LocaleAwarePage>} />
                <Route path="ratings" element={<LocaleAwarePage><RatingPage /></LocaleAwarePage>} />
              </Route>

              {/* Cart: Đặt bàn + Đặt ship */}
              <Route path="/cart" element={<ProtectedRoute><LocaleAwarePage><CartLayout /></LocaleAwarePage></ProtectedRoute>}>
                <Route index element={<LocaleAwarePage><CartIndex /></LocaleAwarePage>} />
                <Route path="bookings" element={<LocaleAwarePage><BookingsPage /></LocaleAwarePage>} />
                <Route path="deliveries" element={<LocaleAwarePage><DeliveriesPage /></LocaleAwarePage>} />
              </Route>
                <Route path="/courier/deliveries" element={<ProtectedRoute requireCourier><LocaleAwarePage><CourierDeliveriesPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/kitchen" element={<ProtectedRoute requireKitchen={true}><LocaleAwarePage><KitchenPortalPage /></LocaleAwarePage></ProtectedRoute>} />

              {/* Admin Routes */}
              <Route path="/admin/restaurant" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminRestaurantPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/staff-interaction" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminStaffInteractionPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/dashboard" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminDashboardPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/users" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminUsersPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/stocks" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminStockPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/menu" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminMenuManagement /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/orders" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminOrdersLayout /></LocaleAwarePage></ProtectedRoute>}>
                <Route index element={<Navigate to="/admin/orders/bookings" replace />} />
                <Route path="bookings" element={<LocaleAwarePage><AdminBookingsTab /></LocaleAwarePage>} />
                <Route path="deliveries" element={<LocaleAwarePage><AdminDeliveriesTab /></LocaleAwarePage>} />
                <Route path="refunds" element={<LocaleAwarePage><AdminRefundsTab /></LocaleAwarePage>} />
                <Route path="transfers" element={<LocaleAwarePage><AdminTransferQueue /></LocaleAwarePage>} />
              </Route>
              <Route path="/admin/sale-off" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><AdminSaleOffPage /></LocaleAwarePage></ProtectedRoute>} />
              <Route path="/admin/rejection-result" element={<ProtectedRoute requireAdmin={true}><LocaleAwarePage><RejectionResultPage /></LocaleAwarePage></ProtectedRoute>} />
              {/*Payment*/}
              <Route path="/payment-result" element={<LocaleAwarePage><PaymentResultPage /></LocaleAwarePage>} />

              {/* Fallback */}
              <Route path="*" element={<Navigate to="/" />} />
            </Routes>
          </Layout>
      </AuthProvider>
    </BrowserRouter>
  );
}

// Mount App to #app
const container = document.getElementById('app');
if (container) {
  // Vite can re-evaluate this entry during HMR while the DOM container remains
  // mounted. Reuse the existing React root so HMR does not try to mount a
  // second root over the same container.
  const root = import.meta.hot?.data?.root ?? createRoot(container);
  root.render(<App />);

  if (import.meta.hot) {
    import.meta.hot.dispose((data) => {
      data.root = root;
    });
  }
}
