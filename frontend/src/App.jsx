import React, { useEffect, useState } from 'react';
import { BrowserRouter, Routes, Route, Link } from 'react-router-dom';

// Authentication screens are defined in one file.
import {
  Welcome,
  ForgotPassword,
  Login,
  Register,
  ResetPassword,
  SetNewPassword,
} from './pages/Auth/auth';

import Dashboard from './pages/Dashboard/Dashboard';
import HvLength from './pages/HvLength/HvLength';
import AssetsPage from './pages/Assets/AssetsPage';
import ReportsPage from './pages/Reports/ReportsPage';
import SegmentsPage from './pages/Segments/SegmentsPage';
import LinePetrol from './pages/LinePetrol/LinePetrol';
import ProtectedRoute from './components/ProtectedRoute';
import AdminUsers from './pages/Admin/AdminUsers';
import axiosClient from './api/axiosClient';

// Styles for the status pages below. Auth.jsx imports this too; importing
// the same stylesheet twice is harmless, webpack includes it once.
import './pages/Auth/auth.css';

/* =====================================================================
   STATUS PAGES
   Defined here rather than in their own files, so there are no extra
   imports to resolve. Move them out later if they grow.
   ===================================================================== */

function StatusPage({ code, title, message, actionTo, actionLabel }) {
  return (
    <div className="auth-main" style={{ minHeight: '100vh' }}>
      <div className="auth-card anim-fade-up" style={{ textAlign: 'center' }}>
        <div
          style={{
            fontSize: 64,
            fontWeight: 700,
            lineHeight: 1,
            color: 'var(--brand-amber)',
            marginBottom: 12,
          }}
        >
          {code}
        </div>
        <h1>{title}</h1>
        <p className="sub">{message}</p>
        <Link to={actionTo}>
          <button className="auth-submit">{actionLabel}</button>
        </Link>
      </div>
    </div>
  );
}

const NotFound = () => (
  <StatusPage
    code="404"
    title="Page not found"
    message="That address does not match anything in this system."
    actionTo="/"
    actionLabel="Back to home"
  />
);

const Unauthorized = () => (
  <StatusPage
    code="401"
    title="Not signed in"
    message="Your session has ended. Sign in again to continue."
    actionTo="/login"
    actionLabel="Sign in"
  />
);

const Forbidden = () => (
  <StatusPage
    code="403"
    title="No access to this depot"
    message="Your role does not permit this. An administrator can widen your scope."
    actionTo="/dashboard"
    actionLabel="Back to dashboard"
  />
);

const ServerError = () => (
  <StatusPage
    code="500"
    title="Something broke on the server"
    message="The request could not be completed. Try again, or contact IT if it persists."
    actionTo="/"
    actionLabel="Back to home"
  />
);

function SignOutButton() {
  const [error, setError] = useState('');

  const logout = async () => {
    try {
      await axiosClient.post('/auth/logout');
      localStorage.removeItem('ceb_token');
      localStorage.removeItem('ceb_user');
      sessionStorage.removeItem('ceb_token');
      sessionStorage.removeItem('ceb_user');
      window.location.assign(`${process.env.PUBLIC_URL || ''}/`);
    } catch (requestError) {
      setError(requestError.response?.data?.message || 'Could not sign out. Please try again.');
    }
  };

  return (
    <>
      {error && <p className="field-error" role="alert">{error}</p>}
      <button className="auth-submit" type="button" onClick={logout}>Sign out</button>
    </>
  );
}

function RoleDashboard({ title, description }) {
  return (
    <main className="auth-main" style={{ minHeight: '100vh' }}>
      <section className="auth-card">
        <h1>{title}</h1>
        <p className="sub">{description}</p>
        <SignOutButton />
      </section>
    </main>
  );
}

function GuestDashboard() {
  const [stats, setStats] = useState(null);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    axiosClient.get('/public/stats')
      .then(({ data }) => {
        if (active) setStats(data);
      })
      .catch((requestError) => {
        if (active) setError(requestError.response?.data?.message || 'Could not load the public summary.');
      });
    return () => { active = false; };
  }, []);

  return (
    <main className="auth-main" style={{ minHeight: '100vh' }}>
      <section className="auth-card">
        <h1>Guest dashboard</h1>
        <p className="sub">Public, read-only province summary.</p>
        {error && <p className="field-error" role="alert">{error}</p>}
        {!stats && !error && <p role="status">Loading summary...</p>}
        {stats && (
          <dl>
            <dt>Areas</dt><dd>{stats.area_count}</dd>
            <dt>Consumer service centres</dt><dd>{stats.csc_count}</dd>
            <dt>Transformers</dt><dd>{stats.transformer_count}</dd>
            <dt>Asset types</dt><dd>{stats.asset_type_count}</dd>
          </dl>
        )}
        <SignOutButton />
      </section>
    </main>
  );
}

const App = () => (
  <BrowserRouter basename={process.env.PUBLIC_URL}>
    <Routes>
      {/* ---------- public ---------- */}
      <Route path="/" element={<Welcome />} />
      <Route path="/login" element={<Login />} />
      <Route path="/register" element={<Register />} />
      <Route path="/forgot-password" element={<ForgotPassword />} />
      <Route path="/reset-password" element={<ResetPassword />} />
      <Route
        path="/set-new-password"
        element={
          <ProtectedRoute allowPasswordSetup>
            <SetNewPassword />
          </ProtectedRoute>
        }
      />

      {/* ---------- protected ---------- */}
      <Route
        path="/dashboard"
        element={
          <ProtectedRoute>
            <Dashboard />
          </ProtectedRoute>
        }
      />

      {[
        ['/admin/dashboard', ['ADMIN']],
        ['/ce/dashboard', ['CE']],
        ['/ee/dashboard', ['EE']],
        ['/es/dashboard', ['ES']],
      ].map(([path, roles]) => (
        <Route
          key={path}
          path={path}
          element={
            <ProtectedRoute allowedRoles={roles}>
              <Dashboard />
            </ProtectedRoute>
          }
        />
      ))}

      <Route
        path="/admin/users"
        element={
          <ProtectedRoute allowedRoles={['ADMIN']}>
            <AdminUsers />
          </ProtectedRoute>
        }
      />

      <Route
        path="/draftsman/dashboard"
        element={
          <ProtectedRoute allowedRoles={['DRAFTSMAN']}>
            <RoleDashboard
              title="Draftsman dashboard"
              description="Your account is limited to your drawings and drafts. The drawings workspace is not available in this installation yet."
            />
          </ProtectedRoute>
        }
      />

      <Route
        path="/guest/dashboard"
        element={
          <ProtectedRoute allowedRoles={['GUEST']}>
            <GuestDashboard />
          </ProtectedRoute>
        }
      />

      <Route
        path="/hv-length"
        element={
          <ProtectedRoute allowedRoles={['ADMIN', 'CE', 'EE', 'ES']}>
            <HvLength />
          </ProtectedRoute>
        }
      />

      <Route
        path="/assets"
        element={
          <ProtectedRoute allowedRoles={['ADMIN', 'CE', 'EE', 'ES']}>
            <AssetsPage />
          </ProtectedRoute>
        }
      />

      <Route
        path="/reports"
        element={
          <ProtectedRoute allowedRoles={['ADMIN', 'CE', 'EE']}>
            <ReportsPage />
          </ProtectedRoute>
        }
      />

      <Route
        path="/segments"
        element={
          <ProtectedRoute allowedRoles={['ADMIN', 'CE', 'EE', 'ES']}>
            <SegmentsPage />
          </ProtectedRoute>
        }
      />

      <Route
        path="/line-patrolling"
        element={
          <ProtectedRoute allowedRoles={['ADMIN', 'CE', 'EE', 'ES']}>
            <LinePetrol />
          </ProtectedRoute>
        }
      />

      {/* ---------- status ---------- */}
      <Route path="/unauthorized" element={<Unauthorized />} />
      <Route path="/forbidden" element={<Forbidden />} />
      <Route path="/server-error" element={<ServerError />} />

      {/* ---------- fallback ---------- */}
      <Route path="*" element={<NotFound />} />
    </Routes>
  </BrowserRouter>
);

export default App;
