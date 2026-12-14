import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import axiosClient, { initializeCsrfCookie } from '../../api/axiosClient';
import './AdminUsers.css';

const ROLES = ['ADMIN', 'CE', 'EE', 'ES', 'DRAFTSMAN', 'GUEST'];
const SCOPES = ['province', 'area', 'service_centre', 'own_records'];
const SCOPES_BY_ROLE = {
  ADMIN: ['province'],
  CE: ['province', 'area'],
  EE: ['area'],
  ES: ['area', 'service_centre'],
  DRAFTSMAN: ['area', 'own_records'],
  GUEST: ['own_records'],
};
const DEFAULT_SCOPES = {
  ADMIN: 'province',
  CE: 'province',
  EE: 'area',
  ES: 'area',
  DRAFTSMAN: 'own_records',
  GUEST: 'own_records',
};

function csvCell(value) {
  const text = String(value ?? '');
  return `"${text.replaceAll('"', '""')}"`;
}

function saveCsv(credentials) {
  const rows = [
    ['name', 'username', 'email', 'temporary_password'],
    ...credentials.map((credential) => [
      credential.name,
      credential.username,
      credential.email || '',
      credential.temporary_password,
    ]),
  ];
  const contents = rows.map((row) => row.map(csvCell).join(',')).join('\r\n');
  const url = URL.createObjectURL(new Blob([contents], { type: 'text/csv;charset=utf-8' }));
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = 'user-credentials.csv';
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function requestErrorMessage(requestError, fallback) {
  const validation = Object.values(requestError.response?.data?.errors || {}).flat().find(Boolean);
  return validation || requestError.response?.data?.message || fallback;
}

const emptyUser = {
  full_name: '',
  username: '',
  email: '',
  role_code: 'EE',
  scope_level: 'area',
};

export default function AdminUsers() {
  const [users, setUsers] = useState([]);
  const [assignments, setAssignments] = useState({});
  const [locations, setLocations] = useState({ areas: [], cscs: [] });
  const [user, setUser] = useState(emptyUser);
  const [credentials, setCredentials] = useState([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setError('');
    try {
      const [usersResponse, optionsResponse] = await Promise.all([
        axiosClient.get('/admin/users'),
        axiosClient.get('/network/assets/options'),
      ]);
      setUsers(usersResponse.data);
      setAssignments(Object.fromEntries(usersResponse.data.map((account) => [
        account.user_id,
        {
          role_code: account.role_code,
          scope_level: SCOPES_BY_ROLE[account.role_code]?.includes(account.scope_level)
            ? account.scope_level
            : DEFAULT_SCOPES[account.role_code] || account.scope_level,
          area_id: account.area_id || '',
          service_centre_id: account.service_centre_id || '',
        },
      ])));
      setLocations({
        areas: optionsResponse.data.areas || [],
        cscs: optionsResponse.data.cscs || [],
      });
    } catch (requestError) {
      setError(requestError.response?.data?.message || 'Could not load user management data.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const submitUsers = async (rows) => {
    setBusy(true);
    setError('');
    setNotice('');
    setCredentials([]);
    try {
      await initializeCsrfCookie();
      const { data } = await axiosClient.post('/admin/users', { users: rows });
      setCredentials(data.credentials || []);
      setNotice(data.message);
      setUser(emptyUser);
      await load();
    } catch (requestError) {
      setError(requestErrorMessage(requestError, 'Could not create users.'));
    } finally {
      setBusy(false);
    }
  };

  const updateUser = async (target, changes) => {
    setError('');
    setNotice('');
    try {
      await initializeCsrfCookie();
      const { data } = await axiosClient.patch(`/admin/users/${encodeURIComponent(target.user_id)}`, changes);
      setNotice(data.message);
      await load();
    } catch (requestError) {
      setError(requestErrorMessage(requestError, 'Could not update this account.'));
    }
  };

  const resetPassword = async (target) => {
    setError('');
    setNotice('');
    setCredentials([]);
    try {
      await initializeCsrfCookie();
      const { data } = await axiosClient.post(
        `/admin/users/${encodeURIComponent(target.user_id)}/reset-password`
      );
      setCredentials([data.credential]);
      setNotice(data.message);
      await load();
    } catch (requestError) {
      setError(requestError.response?.data?.message || 'Could not reset this password.');
    }
  };

  const deleteUser = async (target) => {
    if (!window.confirm(`Permanently remove ${target.full_name}'s account?`)) return;
    setError('');
    setNotice('');
    try {
      await initializeCsrfCookie();
      const { data } = await axiosClient.delete(`/admin/users/${encodeURIComponent(target.user_id)}`);
      setNotice(data.message);
      await load();
    } catch (requestError) {
      setError(requestError.response?.data?.message || 'Could not delete this account.');
    }
  };

  const updateAssignment = (target, key, value) => {
    setAssignments((current) => ({
      ...current,
      [target.user_id]: {
        ...current[target.user_id],
        [key]: value,
        ...(key === 'role_code' ? { scope_level: DEFAULT_SCOPES[value] } : {}),
        ...(key === 'area_id' ? { service_centre_id: '' } : {}),
      },
    }));
  };

  const updateField = (event) => {
    const { name, value } = event.target;
    setUser((current) => ({
      ...current,
      [name]: value,
      ...(name === 'role_code' ? { scope_level: DEFAULT_SCOPES[value] } : {}),
    }));
  };

  return (
    <main className="admin-users-page">
      <div className="admin-users-content">
        <header className="admin-users-heading">
          <Link to="/admin/dashboard" className="admin-users-back">&larr; Back to dashboard</Link>
          <h1><span>User</span> management</h1>
          <p>Create accounts, assign roles, and issue temporary credentials.</p>
        </header>

        <section className="admin-users-card">
          {error && <p className="admin-users-error" role="alert">{error}</p>}
          {notice && <p className="admin-users-notice" role="status">{notice}</p>}
          <form onSubmit={(event) => { event.preventDefault(); submitUsers([user]); }}>
            <h2>Create a user</h2>
            <div className="field-row">
              <label className="field">Name
                <input value={user.full_name} name="full_name" onChange={updateField} required maxLength={120} />
              </label>
              <label className="field">Username
                <input value={user.username} name="username" onChange={updateField} required maxLength={50} />
              </label>
            </div>
            <div className="field-row">
              <label className="field">Email (optional)
                <input type="email" value={user.email} name="email" onChange={updateField} />
              </label>
              <label className="field">Role
                <select value={user.role_code} name="role_code" onChange={updateField}>
                  {ROLES.map((role) => <option key={role}>{role}</option>)}
                </select>
              </label>
            </div>
            <p className="admin-users-hint">Area and service-centre assignments can be added or changed later.</p>
            <button className="admin-users-submit" type="submit" disabled={busy}>
              {busy ? 'Creating...' : 'Create user'}
            </button>
          </form>

          {credentials.length > 0 && (
            <section className="credential-list" aria-live="polite">
              <h2>Temporary credentials (shown once)</h2>
              <p>Save or print this list now. Passwords are not stored in readable form.</p>
              {credentials.map((credential) => (
                <p key={`${credential.username}-${credential.temporary_password}`}>
                  {credential.name} · {credential.username} · <strong>{credential.temporary_password}</strong>
                </p>
              ))}
              <button type="button" onClick={() => saveCsv(credentials)}>Download CSV</button>
              <button type="button" onClick={() => window.print()}>Print / Save PDF</button>
            </section>
          )}
        </section>

        <a className="admin-users-accounts-link" href="#admin-user-accounts">View all accounts <span aria-hidden="true">→</span></a>

        <section id="admin-user-accounts" className="admin-users-accounts">
          <h2>Accounts</h2>
          {users.length === 0 ? (
            <p className="admin-users-empty">No accounts to show.</p>
          ) : (
            <div className="admin-user-table-wrap">
              <table className="admin-user-table">
                <thead>
                  <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Role</th>
                    <th scope="col">Scope</th>
                    <th scope="col">Area</th>
                    <th scope="col">Service centre</th>
                    <th scope="col">Status</th>
                    <th scope="col">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {users.map((target) => (
                    <tr key={target.user_id}>
                      <td className="admin-user-account-cell">
                        <strong>{target.full_name}</strong>
                        <span className="admin-user-username">({target.username})</span>
                        <span className="admin-user-email">{target.email || 'No email'}</span>
                      </td>
                      <td>
                        <select aria-label={`Role for ${target.full_name}`}
                          value={assignments[target.user_id]?.role_code || target.role_code}
                          onChange={(event) => updateAssignment(target, 'role_code', event.target.value)}>
                          {ROLES.map((role) => <option key={role}>{role}</option>)}
                        </select>
                      </td>
                      <td>
                        <select aria-label={`Scope for ${target.full_name}`}
                          value={assignments[target.user_id]?.scope_level || target.scope_level}
                          onChange={(event) => updateAssignment(target, 'scope_level', event.target.value)}>
                          {(SCOPES_BY_ROLE[assignments[target.user_id]?.role_code || target.role_code] || SCOPES)
                            .map((scope) => <option key={scope}>{scope}</option>)}
                        </select>
                      </td>
                      <td>
                        <select aria-label={`Area for ${target.full_name}`}
                          value={assignments[target.user_id]?.area_id || ''}
                          onChange={(event) => updateAssignment(target, 'area_id', event.target.value)}>
                          <option value="">No area</option>
                          {locations.areas.map((area) => (
                            <option key={area.area_id} value={area.area_id}>{area.area_name}</option>
                          ))}
                        </select>
                      </td>
                      <td>
                        <select aria-label={`Service centre for ${target.full_name}`}
                          value={assignments[target.user_id]?.service_centre_id || ''}
                          onChange={(event) => updateAssignment(target, 'service_centre_id', event.target.value)}>
                          <option value="">No CSC</option>
                          {locations.cscs
                            .filter((csc) => !assignments[target.user_id]?.area_id || csc.area_id === assignments[target.user_id].area_id)
                            .map((csc) => (
                              <option key={csc.csc_id} value={csc.csc_id}>{csc.csc_name}</option>
                            ))}
                        </select>
                      </td>
                      <td>
                        <span className={`admin-user-status${target.is_active ? ' is-active' : ' is-inactive'}`}>
                          {target.is_active ? 'Active' : 'Inactive'}
                        </span>
                        {target.must_change_password && (
                          <span className="admin-user-password-note"> · Password change required</span>
                        )}
                      </td>
                      <td>
                        <div className="admin-user-actions">
                          <button type="button" aria-label={`Save role, scope, and location for ${target.full_name}`}
                            title="Save role, scope, and location"
                            onClick={() => updateUser(target, assignments[target.user_id])}>
                            Save
                          </button>
                          <button type="button" aria-label={`Reset password for ${target.full_name}`}
                            onClick={() => resetPassword(target)}>Reset password</button>
                          <button type="button" aria-label={`${target.is_active ? 'Deactivate' : 'Activate'} ${target.full_name}`}
                            onClick={() => updateUser(target, { is_active: !target.is_active })}>
                            {target.is_active ? 'Deactivate' : 'Activate'}
                          </button>
                          <button type="button" aria-label={`Delete ${target.full_name}`}
                            onClick={() => deleteUser(target)}>Delete</button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      </div>
    </main>
  );
}
