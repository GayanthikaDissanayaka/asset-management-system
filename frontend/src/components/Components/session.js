import { useEffect, useState } from 'react';

import axiosClient from '../../api/axiosClient';

/* =====================================================================
   Who is signed in, and what they are allowed to do.

   The browser authenticates with the HttpOnly Sanctum session cookie.
   Identity and role are always fetched from the server.

   This is for the INTERFACE only — deciding whether to offer a button.
   It is not a security boundary. The server checks the same roles on
   every write, and a viewer who reached the endpoint another way still
   gets a 403. Never treat this as the gate.
   ===================================================================== */

/** Roles allowed to record network data. Mirrors the API's route gate. */
export const WRITE_ROLES = ['ADMIN', 'CE', 'EE', 'ES'];

/**
 * The signed-in user, confirmed against the server on mount.
 */
export function useCurrentUser() {
  const [user, setUser] = useState(null);

  useEffect(() => {
    let cancelled = false;

    axiosClient
      .get('/auth/me')
      .then(({ data }) => {
        if (cancelled || !data) return;
        setUser(data);
      })
      .catch(() => {
        // Offline, or the token has expired. The stored copy still says
        // who they were, and every write is checked server-side anyway.
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return user;
}

export function canWriteNetwork(user) {
  return Boolean(user && WRITE_ROLES.includes(user.role));
}

/**
 * Turns a failed write into something worth reading.
 *
 * 401 and 403 mean different things and need different advice: one is
 * "sign in again", the other is "you are signed in but not permitted".
 */
export function describeWriteError(err, fallback) {
  const status = err.response?.status;

  if (status === 401) {
    return 'Your session has ended. Sign in again to record data.';
  }

  if (status === 403) {
    return (
      err.response?.data?.message ||
      'Your role does not allow recording network data. An administrator can widen your access.'
    );
  }

  return (
    err.response?.data?.message ||
    (err.response
      ? `The server returned ${status}.`
      : fallback ||
        'Could not reach the API. Check that Laravel is running on port 8000.')
  );
}
