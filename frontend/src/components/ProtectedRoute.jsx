import React, { useEffect, useState } from 'react';
import { Navigate, useLocation } from 'react-router-dom';

import axiosClient from '../api/axiosClient';
import { ROLE_HOME } from '../pages/Auth/auth';

const ProtectedRoute = ({
  children,
  allowedRoles,
  allowPasswordSetup = false,
}) => {
  const location = useLocation();
  const [status, setStatus] = useState('loading');
  const [user, setUser] = useState(null);

  useEffect(() => {
    let active = true;
    axiosClient
      .get('/auth/me')
      .then(({ data }) => {
        if (!active) return;
        setUser(data);
        setStatus('authenticated');
      })
      .catch(() => {
        if (active) setStatus('unauthenticated');
      });

    return () => {
      active = false;
    };
  }, []);

  if (status === 'loading') {
    return <div className="protected-route-loading" role="status">Checking your sign-in...</div>;
  }

  if (status === 'unauthenticated') {
    return <Navigate to="/login" replace state={{ from: location.pathname }} />;
  }

  if (user?.must_change_password && !allowPasswordSetup) {
    return <Navigate to="/set-new-password" replace />;
  }

  if (!user?.must_change_password && location.pathname === '/dashboard') {
    return <Navigate to={ROLE_HOME[user?.role] || '/login'} replace />;
  }

  if (!user?.must_change_password && allowPasswordSetup) {
    return <Navigate to={ROLE_HOME[user?.role] || '/login'} replace />;
  }

  if (
    allowedRoles
    && user?.role !== 'ADMIN'
    && !allowedRoles.includes(user?.role)
  ) {
    return <Navigate to={ROLE_HOME[user?.role] || '/login'} replace />;
  }

  return children;
};

export default ProtectedRoute;
