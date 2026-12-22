export const CONFIG_SECTIONS = [
  {
    id: 'live',
    label: 'Live',
    title: 'Live Settings',
    icon: '🔴',
    tabs: [
      { group: 'live_gate', label: 'Order Gate' },
      { group: 'live_strategies', label: 'Strategy' },
      { group: 'live_risk', label: 'Risk & Size' },
      { group: 'live', label: 'Trading' },
      { group: 'live_caps', label: 'Profit & Loss' },
      { group: 'live_polling', label: 'Positions' },
    ],
  },
  {
    id: 'paper',
    label: 'Paper',
    title: 'Paper Settings',
    icon: '🧪',
    tabs: [
      { group: 'paper_strategies', label: 'Strategy' },
      { group: 'paper_risk', label: 'Risk & Size' },
      { group: 'paper', label: 'Trading' },
      { group: 'paper_caps', label: 'Profit & Loss' },
      { group: 'paper_polling', label: 'Positions' },
    ],
  },
  {
    id: 'strategies',
    label: 'Strategies',
    title: 'Strategy Parameters',
    icon: '🪜',
    tabs: [
      { group: 'martingale', label: 'Martingale DCA' },
    ],
  },
  {
    id: 'signals',
    label: 'Signals',
    title: 'Telegram & Signal Watch',
    icon: '📡',
    tabs: [
      { group: 'telegram', label: 'Telegram' },
      { group: 'signal_watch', label: 'Signal Watch' },
    ],
  },
  {
    id: 'system',
    label: 'System',
    title: 'System & Market',
    icon: '⚙️',
    tabs: [
      { group: 'dashboard', label: 'Dashboard' },
      { group: 'market', label: 'Market Data' },
      { group: 'shared', label: 'Shared Trading' },
      { group: 'fees', label: 'Fees' },
      { group: 'indicators', label: 'Indicators' },
    ],
  },
];

export function findSectionByGroup(groupKey) {
  return (
    CONFIG_SECTIONS.find((sec) => sec.tabs.some((t) => t.group === groupKey))
    || CONFIG_SECTIONS[0]
  );
}
