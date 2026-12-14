import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import axiosClient from '../../api/axiosClient';

import SummaryCards from '../../components/Components/SummaryCards';
import AreaChart from '../../components/Components/AreaChart';
import AssetCategoryChart from '../../components/Components/AssetCategoryChart';
import TransformerPlaceChart from '../Transformers/TransformerPlaceChart';
import PlaceProfile from '../../components/Components/PlaceProfile';
import TileDetailDialog from '../../components/Components/TileDetailDialog';
import ManageNetworkRecordsDialog from '../../components/Components/ManageNetworkRecordsDialog';
import NetworkLocationDialog from '../../components/Components/NetworkLocationDialog';
import NotificationBell from '../../components/Components/NotificationBell';
import PlaceFilter, {
  isPlaceSet,
  placeParams,
  describePlace,
  completePlace,
} from '../../components/Components/PlaceFilter';
import TransformerMixChart from '../Transformers/TransformerMixChart';
import ApprovalsDialog from '../../components/Components/ApprovalsDialog';
import HistoryDialog from '../../components/Components/HistoryDialog';
import GlobalSearch from '../../components/Components/GlobalSearch';
import { toArray, pick, readTransformerRecords } from '../../components/Components/data';
import { useCurrentUser, canWriteNetwork } from '../../components/Components/session';
import ImportDialog from '../../components/Components/ImportDialog';
import AddAssetsDialog from '../Assets/AddAssetsDialog';
import AddSegmentDialog from '../../components/Components/AddSegmentDialog';

import edlMark from '../Auth/edl-mark.png';

import './Dashbord.css';
import '../Assets/assets.css';

const Icon = {
  Assets: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <rect x="3" y="3" width="7" height="7" rx="1.5" />
      <rect x="14" y="3" width="7" height="7" rx="1.5" />
      <rect x="3" y="14" width="7" height="7" rx="1.5" />
      <rect x="14" y="14" width="7" height="7" rx="1.5" />
    </svg>
  ),
  Length: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M4 19 19 4" />
      <path d="M4 19h4" />
      <path d="M4 19v-4" />
      <path d="M19 4h-4" />
      <path d="M19 4v4" />
    </svg>
  ),
  Segments: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M5 6h5l4 6h5" />
      <path d="M5 18h5l4-6" />
      <circle cx="5" cy="6" r="2" />
      <circle cx="5" cy="18" r="2" />
      <circle cx="19" cy="12" r="2" />
    </svg>
  ),
  Patrolling: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <circle cx="11" cy="11" r="7" />
      <path d="m20 20-3.5-3.5" />
      <path d="M11 8v3l2 1.5" />
    </svg>
  ),
  Reports: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M6 3h9l5 5v13a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z" />
      <path d="M9 13h6" />
      <path d="M9 17h6" />
      <path d="M9 9h2" />
    </svg>
  ),
  Import: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M12 3v12" />
      <path d="M7 10l5 5 5-5" />
      <path d="M5 21h14" />
    </svg>
  ),
  Approvals: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M9 12l2 2 4-4" />
      <circle cx="12" cy="12" r="9" />
    </svg>
  ),
  History: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M12 7v5l3 2" />
      <path d="M3.5 12a8.5 8.5 0 1 0 2.6-6.1" />
      <path d="M3 4v4h4" />
    </svg>
  ),
  Logout: (props) => (
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M9 21H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h4" />
      <path d="M16 17l5-5-5-5" />
      <path d="M21 12H9" />
    </svg>
  ),
  Refresh: (props) => (
    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" {...props}>
      <path d="M21 12a9 9 0 1 1-2.64-6.36" />
      <path d="M21 4v6h-6" />
    </svg>
  ),
};

const Dashboard = () => {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();

  const [areaTotals, setAreaTotals] = useState([]);
  const [capacityMix, setCapacityMix] = useState([]);
  const [depotSummary, setDepotSummary] = useState([]);
  const [lineLengths, setLineLengths] = useState([]);
  const [assetCategories, setAssetCategories] = useState([]);
  const [assetCategoriesError, setAssetCategoriesError] = useState('');
  const [lineByCsc, setLineByCsc] = useState([]);
  const [placeOptions, setPlaceOptions] = useState(null);

  const [place, setPlace] = useState(() => ({
    provinceId: searchParams.get('province_id') || '',
    areaId: searchParams.get('area_id') || '',
    cscId: searchParams.get('csc_id') || '',
  }));

  const [dataVersion, setDataVersion] = useState(0);
  const [quietTick, setQuietTick] = useState(0);

  const [pendingCount, setPendingCount] = useState(0);
  const [bellKey, setBellKey] = useState(0);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const [welcome, setWelcome] = useState(null);
  const [approvalsOpen, setApprovalsOpen] = useState(false);
  const [historyOpen, setHistoryOpen] = useState(false);
  const [importOpen, setImportOpen] = useState(false);
  const [addAssetsOpen, setAddAssetsOpen] = useState(false);
  const [assetFormOptions, setAssetFormOptions] = useState(null);
  const [assetFormOptionsError, setAssetFormOptionsError] = useState('');
  const [addLengthOpen, setAddLengthOpen] = useState(false);
  const [lengthFormOptions, setLengthFormOptions] = useState(null);
  const [lengthFormOptionsError, setLengthFormOptionsError] = useState('');

  const [tileOpen, setTileOpen] = useState(null);
  const [locationAction, setLocationAction] = useState(null);
  const [manageTransformersAction, setManageTransformersAction] = useState(null);
  const [manageFeedersOpen, setManageFeedersOpen] = useState(false);

  const [mainTab, setMainTab] = useState('overview');
  const [navOpen, setNavOpen] = useState(false);

  const currentUser = useCurrentUser();
  const isAdmin = currentUser?.role === 'ADMIN';
  const mayWrite = canWriteNetwork(currentUser);

  const loadDashboardData = useCallback(async (mode = false) => {
    try {
      if (mode === true) setRefreshing(true);
      setError('');

      const { data } = await axiosClient.get('/dashboard/bootstrap');

      setAreaTotals(data.area_totals || []);
      setCapacityMix(data.capacity_mix || []);
      setDepotSummary(data.depot_summary || []);
      setLineLengths(data.length_by_area || []);
      setLineByCsc(data.length_by_csc || []);
      setLoaded(true);

      if (mode !== 'quiet') setDataVersion((v) => v + 1);
    } catch (err) {
      console.error('Dashboard API Error:', err);

      if (err.response) {
        console.error('Status:', err.response.status);
        console.error('Response:', err.response.data);
      }

      setError(
        err.response?.data?.message ||
          (err.response
            ? `The server returned ${err.response.status}.`
            : 'Could not reach the API. Check that Laravel is running on port 8000.')
      );
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    loadDashboardData(false);
  }, [loadDashboardData]);

  useEffect(() => {
    if (!addAssetsOpen || assetFormOptions) return undefined;

    let cancelled = false;
    setAssetFormOptionsError('');
    axiosClient
      .get('/network/assets/options')
      .then(({ data }) => {
        if (!cancelled) setAssetFormOptions(data);
      })
      .catch((requestError) => {
        if (cancelled) return;
        console.error('Could not load asset entry options:', requestError);
        setAssetFormOptionsError(
          requestError.response
            ? `The server returned ${requestError.response.status} while loading asset options.`
            : 'Could not reach the API while loading asset options.'
        );
      });

    return () => {
      cancelled = true;
    };
  }, [addAssetsOpen, assetFormOptions]);

  const loadLengthFormOptions = useCallback(async () => {
    setLengthFormOptionsError('');
    try {
      const { data } = await axiosClient.get('/network/form-options');
      setLengthFormOptions(data);
    } catch (requestError) {
      console.error('Could not load length entry options:', requestError);
      setLengthFormOptions(null);
      setLengthFormOptionsError(
        requestError.response
          ? `The server returned ${requestError.response.status} while loading length options.`
          : 'Could not reach the API while loading length options.'
      );
    }
  }, []);

  useEffect(() => {
    if (addLengthOpen && !lengthFormOptions) loadLengthFormOptions();
  }, [addLengthOpen, lengthFormOptions, loadLengthFormOptions]);

  useEffect(() => {
    const quiet = () => {
      if (document.visibilityState !== 'visible') return;
      loadDashboardData('quiet');
      setQuietTick((t) => t + 1);
    };

    const timer = setInterval(quiet, 60000);
    window.addEventListener('focus', quiet);

    return () => {
      clearInterval(timer);
      window.removeEventListener('focus', quiet);
    };
  }, [loadDashboardData]);

  const onDataChanged = useCallback(() => {
    loadDashboardData(true);
  }, [loadDashboardData]);

  const onLocationCreated = useCallback((message) => {
    setNotice(message);
    onDataChanged();
    axiosClient
      .get('/network/form-options')
      .then(({ data }) => setPlaceOptions(data))
      .catch((requestError) => {
        console.error('Could not refresh dashboard location options:', requestError);
        setNotice('The location was added, but the place filters could not be refreshed. Refresh the dashboard.');
      });
  }, [onDataChanged]);

  useEffect(() => {
    axiosClient
      .get('/network/form-options')
      .then(({ data }) => setPlaceOptions(data))
      .catch(() => setPlaceOptions({ provinces: [], areas: [], cscs: [] }));
  }, []);

  useEffect(() => {
    let cancelled = false;
    setAssetCategoriesError('');

    axiosClient
      .get('/network/assets/catalog', {
        params: placeParams({
          provinceId: place.provinceId,
          areaId: place.areaId,
          cscId: place.cscId,
        }),
      })
      .then(({ data }) => {
        if (!cancelled) setAssetCategories(data || []);
      })
      .catch((requestError) => {
        console.error('Could not load dashboard component details:', requestError);
        if (!cancelled) {
          setAssetCategories([]);
          setAssetCategoriesError('Unable to load component details. Refresh the dashboard or check your access.');
        }
      });

    return () => {
      cancelled = true;
    };
  }, [place.provinceId, place.areaId, place.cscId, dataVersion, quietTick]);

  useEffect(() => {
    const fromUrl = {
      provinceId: searchParams.get('province_id') || '',
      areaId: searchParams.get('area_id') || '',
      cscId: searchParams.get('csc_id') || '',
    };
    if (isPlaceSet(fromUrl)) setPlace(fromUrl);

    if (searchParams.get('approvals') === 'open' && isAdmin) setApprovalsOpen(true);
  }, [searchParams, isAdmin]);

  const changePlace = useCallback(
    (next) => {
      setPlace(next);
      const params = {};
      if (next.provinceId) params.province_id = next.provinceId;
      if (next.areaId) params.area_id = next.areaId;
      if (next.cscId) params.csc_id = next.cscId;
      setSearchParams(params, { replace: true });
    },
    [setSearchParams]
  );

  useEffect(() => {
    if (!notice) return undefined;
    const t = setTimeout(() => setNotice(''), 5000);
    return () => clearTimeout(t);
  }, [notice]);

  useEffect(() => {
    let greeting = null;

    try {
      const raw = sessionStorage.getItem('ceb_welcome');
      if (raw) {
        greeting = JSON.parse(raw);
        sessionStorage.removeItem('ceb_welcome');
      }
    } catch {
      // Private windows and cleared site data both land here.
    }

    if (greeting && Date.now() - (greeting.at || 0) < 60_000) {
      setWelcome(greeting.name || '');
    }
  }, []);

  useEffect(() => {
    if (welcome === null) return undefined;
    const t = setTimeout(() => setWelcome(null), 9000);
    return () => clearTimeout(t);
  }, [welcome]);

  useEffect(() => {
    const onResize = () => {
      if (window.innerWidth > 820) setNavOpen(false);
    };
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  const placeActive = isPlaceSet(place);
  const scopeLabel = placeActive ? describePlace(place, placeOptions) : '';

  const profilePlace = useMemo(() => {
    const chosen = completePlace(place, placeOptions);
    if (isPlaceSet(chosen)) return chosen;
    const first = placeOptions?.provinces?.[0];
    return first ? { provinceId: String(first.province_id), areaId: '', cscId: '' } : chosen;
  }, [place, placeOptions]);

  const areaById = useMemo(
    () => new Map((placeOptions?.areas || []).map((a) => [String(a.area_id), a])),
    [placeOptions]
  );
  const cscById = useMemo(
    () => new Map((placeOptions?.cscs || []).map((c) => [String(c.csc_id), c])),
    [placeOptions]
  );

  const matchPlace = useCallback(
    (r) => {
      if (!placeActive) return true;

      const csc = pick(r, 'csc_id');
      const hasCsc = csc !== undefined && csc !== null;
      const areaId = pick(r, 'area_id') ?? (hasCsc ? cscById.get(String(csc))?.area_id : undefined);
      const hasArea = areaId !== undefined && areaId !== null;
      const provinceId =
        pick(r, 'province_id') ?? (hasArea ? areaById.get(String(areaId))?.province_id : undefined);

      if (place.cscId) return hasCsc && String(csc) === String(place.cscId);
      if (place.areaId) return hasArea && String(areaId) === String(place.areaId);
      return (
        provinceId !== undefined &&
        provinceId !== null &&
        String(provinceId) === String(place.provinceId)
      );
    },
    [placeActive, place.cscId, place.areaId, place.provinceId, cscById, areaById]
  );

  const shownDepotSummary = useMemo(
    () => toArray(depotSummary).filter(matchPlace),
    [depotSummary, matchPlace]
  );
  const shownMix = useMemo(
    () => toArray(capacityMix).filter(matchPlace),
    [capacityMix, matchPlace]
  );
  const shownAreaTotals = useMemo(
    () => toArray(areaTotals).filter(matchPlace),
    [areaTotals, matchPlace]
  );
  const shownLengths = useMemo(() => {
    if (place.cscId) {
      return toArray(lineByCsc).filter((r) => String(r.csc_id) === String(place.cscId));
    }
    return toArray(lineLengths).filter(matchPlace);
  }, [place.cscId, lineByCsc, lineLengths, matchPlace]);

  const shownAreaCount = useMemo(() => {
    if (!placeOptions) return undefined;
    const areas = toArray(placeOptions?.areas);
    if (place.cscId) {
      const areaId = cscById.get(String(place.cscId))?.area_id;
      return areas.some((area) => String(area.area_id) === String(areaId)) ? 1 : 0;
    }
    if (place.areaId) {
      return areas.some((area) => String(area.area_id) === String(place.areaId)) ? 1 : 0;
    }
    const provinceAreas = place.provinceId
      ? areas.filter((area) => String(area.province_id) === String(place.provinceId))
      : areas;
    return provinceAreas.length;
  }, [placeOptions, place.cscId, place.areaId, place.provinceId, cscById]);

  const focusAreaId =
    place.areaId ||
    (place.cscId ? String(cscById.get(String(place.cscId))?.area_id ?? '') : '');
  const focusAreaName = focusAreaId ? areaById.get(String(focusAreaId))?.area_name : '';

  const areaCscRows = useMemo(() => {
    if (!focusAreaId) return [];
    return toArray(depotSummary)
      .filter((r) => String(pick(r, 'area_id')) === String(focusAreaId))
      .map((r) => ({
        key: pick(r, 'csc_id'),
        label: pick(r, 'csc_name') || 'Unknown',
        value: readTransformerRecords(r),
      }));
  }, [depotSummary, focusAreaId]);

  const profileLevel = profilePlace.cscId
    ? 'csc'
    : profilePlace.areaId
    ? 'area'
    : 'province';

  const mainTabs = useMemo(
    () =>
      [
        { key: 'overview', label: 'Overview' },
        profileLevel !== 'csc' && {
          key: 'places',
          label: profileLevel === 'province' ? 'Areas' : 'CSCs',
        },
        { key: 'feeders', label: 'Feeders' },
      ].filter(Boolean),
    [profileLevel]
  );

  useEffect(() => {
    if (!mainTabs.some((t) => t.key === mainTab)) setMainTab('overview');
  }, [mainTabs, mainTab]);

  const goBack = () => {
    if (window.history.state?.idx > 0) {
      navigate(-1);
    } else {
      navigate('/');
    }
  };

  const handleLogout = async () => {
    try {
      await axiosClient.post('/auth/logout');
    } catch (logoutError) {
      setError(logoutError.response?.data?.message || 'Could not sign out. Please try again.');
      return;
    }

    localStorage.removeItem('ceb_token');
    localStorage.removeItem('ceb_user');
    sessionStorage.removeItem('ceb_token');
    sessionStorage.removeItem('ceb_user');

    navigate('/', { replace: true });
  };

  if (loading) {
    return (
      <div className="dashboard-page dashboard-page-centred">
        <div className="dashboard-loading">
          <div className="loading-spinner" />
          <p>Loading dashboard...</p>
        </div>
      </div>
    );
  }

  if (error && !loaded) {
    return (
      <div className="dashboard-page dashboard-page-centred">
        <div className="dashboard-error">
          <h3>Unable to load dashboard</h3>
          <p>{error}</p>

          <div className="dashboard-error-actions">
            <button onClick={() => loadDashboardData(true)}>Try Again</button>
            <button type="button" className="dashboard-error-back" onClick={goBack}>
              &larr; Back
            </button>
          </div>
        </div>
      </div>
    );
  }

  const navItems = [
    {
      key: 'assets',
      label: 'Add assets',
      icon: Icon.Assets,
      onClick: () => setAddAssetsOpen(true),
      disabled: !mayWrite,
      title: mayWrite
        ? 'Open the asset entry form'
        : 'Your role does not allow recording assets.',
    },
    {
      key: 'length',
      label: 'Add length',
      icon: Icon.Length,
      onClick: () => setAddLengthOpen(true),
      disabled: !mayWrite,
      title: mayWrite
        ? 'Open the length entry form'
        : 'Your role does not allow recording line.',
    },
  ];

  navItems.push({
    key: 'segments',
    label: 'Segments',
    icon: Icon.Segments,
    onClick: () => navigate('/segments'),
    title: 'Search segments and manage map images',
  });

  navItems.push({
    key: 'line-patrolling',
    label: 'Line Patrolling',
    icon: Icon.Patrolling,
    onClick: () => navigate('/line-patrolling'),
    title: 'Inspect and monitor power lines',
  });

  if (isAdmin || ['CE', 'EE'].includes(currentUser?.role)) {
    navItems.push({
      key: 'reports',
      label: 'Reports',
      icon: Icon.Reports,
      onClick: () => navigate('/reports'),
      title: 'Build a report, download it, or keep a dated copy in the project',
    });
  }

  if (isAdmin || currentUser?.role === 'CE') {
    navItems.push({
      key: 'history',
      label: 'History',
      icon: Icon.History,
      onClick: () => setHistoryOpen(true),
      title: 'What changed, who changed it, and what it was before',
    });
  }

  navItems.push({
    key: 'import',
    label: 'Import',
    icon: Icon.Import,
    onClick: () => setImportOpen(true),
    disabled: !mayWrite,
    title: mayWrite
      ? 'Load a spreadsheet of segments'
      : 'Your role cannot load data. An administrator can widen your access.',
  });

  if (isAdmin) {
    navItems.push({
      key: 'users',
      label: 'User management',
      icon: Icon.Assets,
      onClick: () => navigate('/admin/users'),
      title: 'Create users, assign roles and scope, and reset passwords',
    });
    navItems.push({
      key: 'approvals',
      label: 'Approvals',
      icon: Icon.Approvals,
      onClick: () => setApprovalsOpen(true),
      badge: pendingCount > 0 ? pendingCount : null,
      title:
        pendingCount > 0
          ? `${pendingCount} access request${pendingCount === 1 ? '' : 's'} waiting`
          : 'Give a signed-up user their role and depot',
    });
  }

  return (
    <div className={`dashboard-page${refreshing ? ' is-refreshing' : ''}`}>
      <header className="dashboard-header">
        <div className="dashboard-identity">
          <button
            type="button"
            className="dashboard-back"
            onClick={goBack}
          >
            &larr; Back
          </button>

          <button
            type="button"
            className="dashboard-nav-toggle"
            onClick={() => setNavOpen((o) => !o)}
            aria-label="Toggle menu"
            aria-expanded={navOpen}
          >
            <span />
            <span />
            <span />
          </button>

          <img
            src={edlMark}
            alt=""
            className="dashboard-logo"
            width={32}
            height={32}
          />

          <div className="dashboard-titles">
            <h1>Dashboard</h1>
            <p>CEB Uva Province &middot; Network Asset Management</p>
          </div>
        </div>

        <div className="dashboard-header-tools">
          <GlobalSearch />

          <button
            className="refresh-button refresh-button-header"
            onClick={() => loadDashboardData(true)}
            disabled={refreshing}
            title="Refresh dashboard data"
          >
            <Icon.Refresh className={refreshing ? 'is-spinning' : ''} />
            <span>{refreshing ? 'Refreshing...' : 'Refresh'}</span>
          </button>

          <div className="dashboard-notify-box">
            <NotificationBell
              onReview={() => setApprovalsOpen(true)}
              onCount={setPendingCount}
              refreshKey={bellKey}
            />
          </div>
        </div>
      </header>

      {navOpen && (
        <div className="dashboard-nav-scrim" onClick={() => setNavOpen(false)} />
      )}

      <div className="dashboard-shell">
        <aside className={`dashboard-sidebar${navOpen ? ' is-open' : ''}`}>
          {(notice || error) && (
            <div className="sidebar-status">
              {notice && (
                <span className="dashboard-inline-notice" role="status">
                  {notice}
                </span>
              )}
              {error && (
                <span className="dashboard-inline-error" role="status">
                  Refresh failed
                </span>
              )}
            </div>
          )}

          <nav className="sidebar-nav" aria-label="Dashboard sections">
            {navItems.map((item) => {
              const ItemIcon = item.icon;
              return (
                <button
                  key={item.key}
                  type="button"
                  className="sidebar-nav-item"
                  onClick={() => {
                    item.onClick();
                    setNavOpen(false);
                  }}
                  disabled={item.disabled}
                  title={item.title}
                >
                  <span className="sidebar-nav-icon">
                    <ItemIcon />
                  </span>
                  <span className="sidebar-nav-label">{item.label}</span>
                  {item.badge ? (
                    <span className="sidebar-nav-badge">{item.badge}</span>
                  ) : null}
                </button>
              );
            })}
          </nav>

          <div className="sidebar-footer">
            <button
              type="button"
              className="sidebar-nav-item sidebar-logout"
              onClick={handleLogout}
              title="Log out"
            >
              <span className="sidebar-nav-icon">
                <Icon.Logout />
              </span>
              <span className="sidebar-nav-label">Log out</span>
            </button>
          </div>
        </aside>

        <div className="dashboard-main">
          <div className="dashboard-subbar">
            <PlaceFilter
              options={placeOptions}
              value={completePlace(place, placeOptions)}
              onChange={changePlace}
            />

            <span className="dashboard-scope" aria-live="polite">
              {placeActive ? (
                <>
                  Showing <strong>{scopeLabel}</strong>
                </>
              ) : (
                'Showing the whole province'
              )}
            </span>

            {welcome !== null && (
              <div className="dashboard-welcome dashboard-welcome-inline" role="status">
                <span className="dashboard-welcome-text">
                  Welcome to the CEB Asset Management System
                  {welcome ? (
                    <>
                      , <strong>{welcome}</strong>.
                    </>
                  ) : (
                    '.'
                  )}
                </span>

                <button
                  type="button"
                  className="dashboard-welcome-close"
                  onClick={() => setWelcome(null)}
                  aria-label="Dismiss"
                >
                  &times;
                </button>
              </div>
            )}
          </div>

          <SummaryCards
            cscSummary={shownDepotSummary}
            lineLengths={shownLengths}
            scopeLabel={scopeLabel}
            onOpen={setTileOpen}
            canAdd={isAdmin}
            onAdd={setLocationAction}
            areaCount={shownAreaCount}
          />

          <section className="dashboard-card dashboard-panel">
            <div className="register-toolbar">
              <div className="register-tabs" role="tablist" aria-label="Dashboard detail">
                {mainTabs.map((t) => (
                  <button
                    key={t.key}
                    type="button"
                    role="tab"
                    aria-selected={mainTab === t.key}
                    className={`register-tab${mainTab === t.key ? ' is-active' : ''}`}
                    onClick={() => setMainTab(t.key)}
                  >
                    {t.label}
                  </button>
                ))}
              </div>

              {mainTab === 'feeders' && mayWrite && (
                <div className="register-toolbar-right">
                  <button
                    type="button"
                    className="dash-btn-primary dash-btn-sm"
                    onClick={() => setManageFeedersOpen(true)}
                  >
                    Manage feeders
                  </button>
                </div>
              )}
            </div>

            {mainTab !== 'overview' ? (
              <PlaceProfile
                place={profilePlace}
                placeOptions={placeOptions}
                depotSummary={depotSummary}
                lineLengths={lineLengths}
                lineByCsc={lineByCsc}
                assetCategories={assetCategories}
                assetCategoriesError={assetCategoriesError}
                dataVersion={dataVersion}
                onPickPlace={changePlace}
                tab={mainTab}
              />
            ) : (
              <div className="dashboard-charts">
                <section className="dashboard-panel-cell">
                  {focusAreaId ? (
                    <>
                      <div className="card-header">
                        <div>
                          <h2>Transformers by CSC</h2>
                          <p>
                            CSCs in {focusAreaName || 'this'} area
                            {place.cscId ? ' — the chosen CSC highlighted' : ''}
                          </p>
                        </div>
                        {mayWrite && (
                          <div className="dashboard-card-actions">
                            <button type="button" className="dash-btn-quiet dash-btn-sm" onClick={() => setManageTransformersAction('list')}>
                              Edit / Retire
                            </button>
                            <button type="button" className="dash-btn-primary dash-btn-sm" onClick={() => setManageTransformersAction('add')}>
                              + Add transformer
                            </button>
                          </div>
                        )}
                      </div>

                      <TransformerPlaceChart
                        rows={areaCscRows}
                        highlightKey={place.cscId}
                        emptyMessage="No transformers recorded in this area."
                        onPick={(cscId) =>
                          changePlace(
                            completePlace({ provinceId: '', areaId: '', cscId: String(cscId) }, placeOptions)
                          )
                        }
                      />
                    </>
                  ) : (
                    <>
                      <div className="card-header">
                        <div>
                          <h2>Transformers by Area</h2>
                          <p>Units recorded in each operational area</p>
                        </div>
                        {mayWrite && (
                          <div className="dashboard-card-actions">
                            <button type="button" className="dash-btn-quiet dash-btn-sm" onClick={() => setManageTransformersAction('list')}>
                              Edit / Retire
                            </button>
                            <button type="button" className="dash-btn-primary dash-btn-sm" onClick={() => setManageTransformersAction('add')}>
                              + Add transformer
                            </button>
                          </div>
                        )}
                      </div>

                      <AreaChart
                        data={shownAreaTotals}
                        onPick={(areaId) =>
                          changePlace(
                            completePlace({ provinceId: '', areaId: String(areaId), cscId: '' }, placeOptions)
                          )
                        }
                      />
                    </>
                  )}
                </section>

                <section className="dashboard-panel-cell">
                  <div className="card-header">
                    <h2>Assets by Category</h2>
                    <p>
                      {placeActive
                        ? `Counted items in ${scopeLabel}`
                        : 'Counted items; conductor and line are km, on the Assets page'}
                    </p>
                  </div>

                  <AssetCategoryChart data={assetCategories} />
                </section>

                <section className="dashboard-panel-cell">
                  <div className="card-header">
                    <h2>Transformer Types</h2>
                    <p>
                      {placeActive
                        ? `Transformer types in ${scopeLabel}`
                        : 'How records split between distribution, bulk and generation'}
                    </p>
                  </div>

                  <TransformerMixChart data={shownMix} />
                </section>
              </div>
            )}
          </section>
        </div>
      </div>

      <HistoryDialog open={historyOpen} onClose={() => setHistoryOpen(false)} />

      <ApprovalsDialog
        open={approvalsOpen}
        onClose={() => {
          setApprovalsOpen(false);
          if (searchParams.get('approvals')) {
            const next = new URLSearchParams(searchParams);
            next.delete('approvals');
            setSearchParams(next, { replace: true });
          }
        }}
        onChanged={(message) => {
          setNotice(message);
          setBellKey((k) => k + 1);
        }}
      />

      <TileDetailDialog
        kind={tileOpen}
        onClose={() => setTileOpen(null)}
        scopeLabel={scopeLabel}
        place={completePlace(place, placeOptions)}
        placeOptions={placeOptions}
        depotRows={shownDepotSummary}
        mixRows={shownMix}
        lineLengths={lineLengths}
        lineByCsc={lineByCsc}
        onPickPlace={changePlace}
        canManage={mayWrite}
        dataVersion={dataVersion}
        onDataChanged={onDataChanged}
      />

      {locationAction && (
        <NetworkLocationDialog
          kind={locationAction}
          place={completePlace(place, placeOptions)}
          placeOptions={placeOptions}
          onClose={() => setLocationAction(null)}
          onCreated={onLocationCreated}
        />
      )}

      {manageTransformersAction && (
        <ManageNetworkRecordsDialog
          kind="transformers"
          place={completePlace(place, placeOptions)}
          placeOptions={placeOptions}
          initialAction={manageTransformersAction === 'add' ? 'add' : 'list'}
          onClose={() => setManageTransformersAction(null)}
          onChanged={(message) => {
            setNotice(message);
            onDataChanged();
          }}
        />
      )}

      {manageFeedersOpen && (
        <ManageNetworkRecordsDialog
          kind="feeders"
          place={completePlace(place, placeOptions)}
          placeOptions={placeOptions}
          onClose={() => setManageFeedersOpen(false)}
          onChanged={(message) => {
            setNotice(message);
            onDataChanged();
          }}
        />
      )}

      <AddAssetsDialog
        open={addAssetsOpen}
        options={assetFormOptions}
        optionsError={assetFormOptionsError}
        onClose={() => setAddAssetsOpen(false)}
        onSaved={(result) => {
          if (result.message) setNotice(result.message);
          onDataChanged();
        }}
      />

      <AddSegmentDialog
        open={addLengthOpen}
        options={lengthFormOptions}
        optionsError={lengthFormOptionsError}
        onRetryOptions={loadLengthFormOptions}
        onClose={() => setAddLengthOpen(false)}
        onSaved={(message) => {
          setAddLengthOpen(false);
          setNotice(message);
          onDataChanged();
        }}
      />

      <ImportDialog
        open={importOpen}
        onClose={() => setImportOpen(false)}
        onImported={(message) => {
          setNotice(message);
          onDataChanged();
        }}
      />
    </div>
  );
};

export default Dashboard;