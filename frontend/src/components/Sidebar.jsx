import React, { useMemo } from 'react';
import { CONFIG_SECTIONS } from '../config/settingsSections';

export const Sidebar = React.memo(({
  activeView,
  activeConfigGroup,
  onSelectView,
  onSelectConfigGroup,
  openPositionsCount = 0,
  tradesCount = 0,
  configFields = [],
  modifiedKeys = [],
  collapsed = false,
  onToggleCollapse,
  mobileOpen = false,
  onCloseMobile,
}) => {
  const navItems = useMemo(() => [
    {
      id: 'overview',
      label: 'Overview',
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <rect x="3" y="3" width="7" height="9" rx="1.5" />
          <rect x="14" y="3" width="7" height="5" rx="1.5" />
          <rect x="14" y="12" width="7" height="9" rx="1.5" />
          <rect x="3" y="16" width="7" height="5" rx="1.5" />
        </svg>
      ),
    },
    {
      id: 'positions',
      label: 'Active Positions',
      badge: openPositionsCount,
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6" />
        </svg>
      ),
    },
    {
      id: 'trades',
      label: 'Trade History',
      badge: tradesCount,
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
          <polyline points="14 2 14 8 20 8" />
          <line x1="16" y1="13" x2="8" y2="13" />
          <line x1="16" y1="17" x2="8" y2="17" />
        </svg>
      ),
    },
    {
      id: 'strategies',
      label: 'Strategies & Mode',
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <polygon points="12 2 2 7 12 12 22 7 12 2" />
          <polyline points="2 17 12 22 22 17" />
          <polyline points="2 12 12 17 22 12" />
        </svg>
      ),
    },
    {
      id: 'signals',
      label: 'Signals',
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.37 1.9.72 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.35 1.85.59 2.81.72A2 2 0 0 1 22 16.92z" />
        </svg>
      ),
    },
    {
      id: 'logs',
      label: 'System Logs',
      icon: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <polyline points="4 17 10 11 4 5" />
          <line x1="12" y1="19" x2="20" y2="19" />
        </svg>
      ),
    },
  ], [openPositionsCount, tradesCount]);

  const fieldCountByGroup = useMemo(() => {
    const counts = {};
    (configFields || []).forEach((f) => {
      counts[f.group] = (counts[f.group] || 0) + 1;
    });
    return counts;
  }, [configFields]);

  const dirtyGroups = useMemo(() => {
    const set = new Set();
    if (!modifiedKeys?.length) return set;
    const modSet = new Set(modifiedKeys);
    (configFields || []).forEach((f) => {
      if (modSet.has(f.key)) {
        set.add(f.group);
      }
    });
    return set;
  }, [configFields, modifiedKeys]);

  const handleViewClick = (viewId) => {
    onSelectView(viewId);
    if (mobileOpen && onCloseMobile) onCloseMobile();
  };

  const handleSectionClick = (section) => {
    const alreadyInSection = section.tabs.some((t) => t.group === activeConfigGroup);
    const targetGroup = alreadyInSection ? activeConfigGroup : section.tabs[0].group;
    onSelectConfigGroup(targetGroup);
    if (mobileOpen && onCloseMobile) onCloseMobile();
  };

  return (
    <>
      {mobileOpen && (
        <div
          className="sidebar-backdrop"
          onClick={onCloseMobile}
          aria-hidden="true"
        />
      )}

      <aside className={`dashboard-sidebar ${collapsed ? 'is-collapsed' : ''} ${mobileOpen ? 'is-mobile-open' : ''}`}>
        <div className="sidebar-top-row">
          {!collapsed && (
            <span className="sidebar-brand-label">TERMINAL NAV</span>
          )}
          <button
            type="button"
            className="sidebar-collapse-btn"
            onClick={onToggleCollapse}
            title={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
          >
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
              {collapsed ? (
                <polyline points="9 18 15 12 9 6" />
              ) : (
                <polyline points="15 18 9 12 15 6" />
              )}
            </svg>
          </button>
        </div>

        {/* Terminal Views */}
        <nav className="sidebar-nav-section" aria-label="Dashboard sections">
          {navItems.map((item) => {
            const isActive = activeView === item.id;
            return (
              <button
                key={item.id}
                type="button"
                className={`sidebar-nav-item ${isActive ? 'active' : ''}`}
                onClick={() => handleViewClick(item.id)}
                title={collapsed ? item.label : undefined}
              >
                <span className="sidebar-item-icon">{item.icon}</span>
                {!collapsed && (
                  <>
                    <span className="sidebar-item-label">{item.label}</span>
                    {item.badge !== undefined && (
                      <span className="sidebar-item-badge">{item.badge}</span>
                    )}
                  </>
                )}
              </button>
            );
          })}
        </nav>

        <div className="sidebar-divider" />

        {/* Tabbed Config Sections */}
        <div className="sidebar-configs-header">
          {!collapsed ? (
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '0.25rem' }}>
              <span className="sidebar-brand-label">CONFIGS (.ENV)</span>
              {modifiedKeys.length > 0 && (
                <span className="sidebar-dirty-pill">{modifiedKeys.length} edited</span>
              )}
            </div>
          ) : (
            <div className="sidebar-collapsed-cfg-title" title="Configs (.env)">⚙️</div>
          )}
        </div>

        <div className="sidebar-configs-list" role="list">
          {CONFIG_SECTIONS.map((section) => {
            const isActive = activeView === 'config' && section.tabs.some((t) => t.group === activeConfigGroup);
            const count = section.tabs.reduce((sum, t) => sum + (fieldCountByGroup[t.group] ?? 0), 0);
            const isDirty = section.tabs.some((t) => dirtyGroups.has(t.group));

            return (
              <button
                key={section.id}
                type="button"
                role="listitem"
                className={`sidebar-config-item ${isActive ? 'active' : ''}`}
                onClick={() => handleSectionClick(section)}
                title={collapsed ? section.title : undefined}
              >
                <span className="sidebar-config-icon">{section.icon}</span>
                {!collapsed && (
                  <>
                    <span className="sidebar-config-label">{section.label}</span>
                    <span className="sidebar-config-right">
                      {isDirty && <span className="sidebar-dirty-dot" title="Unsaved changes" />}
                      <span className="sidebar-config-count">{count}</span>
                    </span>
                  </>
                )}
              </button>
            );
          })}
        </div>
      </aside>
    </>
  );
});
