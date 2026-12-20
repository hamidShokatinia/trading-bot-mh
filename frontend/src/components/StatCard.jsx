import React from 'react';

export const StatCard = React.memo(({
  title,
  value,
  meta,
  type = 'neutral', // 'bull', 'bear', 'cyan', 'warn', 'neutral'
  icon,
  badgeText
}) => {
  const getColorClass = () => {
    switch (type) {
      case 'bull':
        return 'text-bull';
      case 'bear':
        return 'text-bear';
      case 'cyan':
        return 'text-cyan';
      case 'warn':
        return 'text-amber';
      default:
        return '';
    }
  };

  return (
    <div className="stat-card">
      <div className="stat-header">
        <span className="stat-title">{title}</span>
        {icon && <div className="stat-icon">{icon}</div>}
      </div>
      <div className={`stat-value ${getColorClass()}`}>
        {value}
      </div>
      {(meta || badgeText) && (
        <div className="stat-meta">
          {badgeText && (
            <span
              style={{
                fontSize: '0.7rem',
                padding: '0.1rem 0.4rem',
                borderRadius: '4px',
                background: 'rgba(255,255,255,0.06)',
                color: 'var(--text-muted)'
              }}
            >
              {badgeText}
            </span>
          )}
          {meta && <span>{meta}</span>}
        </div>
      )}
    </div>
  );
});

