/**
 * Reset paper book to $1000 and clear trade/log history for a fresh SP2L+BTB start.
 * Usage: node scripts/reset-fresh-start.mjs
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import mysql from 'mysql2/promise';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const equity = 1000;

function loadEnv(file) {
  const out = {};
  for (const line of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const t = line.trim();
    if (!t || t.startsWith('#')) continue;
    const i = t.indexOf('=');
    if (i < 0) continue;
    let v = t.slice(i + 1).trim();
    if ((v.startsWith('"') && v.endsWith('"')) || (v.startsWith("'") && v.endsWith("'"))) {
      v = v.slice(1, -1);
    }
    out[t.slice(0, i).trim()] = v;
  }
  return out;
}

function clearLogFiles() {
  const dirs = [
    path.join(root, 'storage', 'logs'),
    path.join(root, 'cron'),
  ];
  let cleared = 0;
  for (const dir of dirs) {
    if (!fs.existsSync(dir)) continue;
    for (const name of fs.readdirSync(dir)) {
      if (!/\.(log|txt)$/i.test(name) && !/^app-/i.test(name)) continue;
      const full = path.join(dir, name);
      if (fs.statSync(full).isFile()) {
        fs.writeFileSync(full, '');
        cleared++;
      }
    }
  }
  // Wipe non-.gitkeep files under storage/logs
  const logDir = path.join(root, 'storage', 'logs');
  if (fs.existsSync(logDir)) {
    for (const name of fs.readdirSync(logDir)) {
      if (name === '.gitkeep') continue;
      const full = path.join(logDir, name);
      try {
        if (fs.statSync(full).isFile()) {
          fs.unlinkSync(full);
          cleared++;
        }
      } catch {}
    }
  }
  return cleared;
}

async function main() {
  const env = loadEnv(path.join(root, '.env'));
  const conn = await mysql.createConnection({
    host: env.DB_HOST || '127.0.0.1',
    port: Number(env.DB_PORT || 3306),
    user: env.DB_USERNAME || env.DB_USER,
    password: env.DB_PASSWORD || env.DB_PASS || '',
    database: env.DB_DATABASE,
    multipleStatements: true,
  });

  const tables = [
    'position_updates',
    'fills',
    'orders',
    'trades',
    'funding_payments',
    'ai_pending_entries',
    'ai_reviews',
    'cursor_position_checks',
    'cursor_worker_requests',
    'risk_events',
    'equity_snapshots',
    'market_snapshots',
    'positions',
  ];

  const results = {};
  await conn.beginTransaction();
  try {
    await conn.query('SET FOREIGN_KEY_CHECKS=0');
    for (const table of tables) {
      try {
        const [rows] = await conn.query(`SELECT COUNT(*) AS c FROM \`${table}\``);
        const before = Number(rows[0]?.c || 0);
        await conn.query(`DELETE FROM \`${table}\``);
        try {
          await conn.query(`ALTER TABLE \`${table}\` AUTO_INCREMENT = 1`);
        } catch {}
        results[table] = before;
      } catch (e) {
        results[table] = `skip: ${e.message}`;
      }
    }

    // Reset paper balance to $1000
    await conn.query(
      `INSERT INTO balances (mode, currency, available, total)
       VALUES ('paper', 'USDT', ?, ?), ('sim', 'USDT', ?, ?)
       ON DUPLICATE KEY UPDATE available = VALUES(available), total = VALUES(total), updated_at = CURRENT_TIMESTAMP`,
      [equity, equity, equity, equity]
    );

    // Seed / enable new strategies
    const strategies = [
      ['SP2L Spike–2Leg', 'sp2l', 'Spike with P-Gap + second-leg tag continuation at 1:1 R:R', 1],
      ['Pro BTB', 'btb', 'Break of structure → retest → continuation close at 1:2 R:R', 1],
      ['VShape', 'v_shape', '2-leg measured move + liquidity sweep + V-reversal', 1],
    ];
    for (const [name, slug, description, enabled] of strategies) {
      await conn.query(
        `INSERT INTO strategies (name, slug, description, enabled, configuration_json)
         VALUES (?, ?, ?, ?, JSON_OBJECT())
         ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP`,
        [name, slug, description, enabled]
      );
      try {
        await conn.query(
          `INSERT INTO strategy_configurations (strategy_slug, enabled, configuration_json)
           VALUES (?, ?, JSON_OBJECT())
           ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), updated_at = CURRENT_TIMESTAMP`,
          [slug, enabled]
        );
      } catch {}
    }

    // Disable AI / unused strategies for a clean paper restart focused on new edge
    const disable = ['ai', 'funding_arbitrage', 'futures_grid', 'statistical_pairs', 'market_making', 'spot_grid', 'dca'];
    for (const slug of disable) {
      try {
        await conn.query('UPDATE strategies SET enabled = 0 WHERE slug = ?', [slug]);
        await conn.query('UPDATE strategy_configurations SET enabled = 0 WHERE strategy_slug = ?', [slug]);
      } catch {}
    }

    await conn.query('SET FOREIGN_KEY_CHECKS=1');
    await conn.commit();
  } catch (e) {
    await conn.rollback();
    throw e;
  } finally {
    await conn.end();
  }

  const clearedLogs = clearLogFiles();

  console.log(JSON.stringify({
    ok: true,
    equity,
    deleted_rows: results,
    cleared_log_files: clearedLogs,
    enabled: ['sp2l', 'btb', 'v_shape'],
  }, null, 2));
}

main().catch((err) => {
  console.error('RESET_FAILED', err.message);
  process.exit(1);
});
