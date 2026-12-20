import { createHash } from 'node:crypto'
import { readFile, readdir, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join, posix } from 'node:path'
import { pathToFileURL } from 'node:url'

const server = process.env.FTP_SERVER || ''
const username = process.env.FTP_USERNAME || ''
const password = process.env.FTP_PASSWORD || ''
const serverDir = (process.env.FTP_SERVER_DIR || '/').replace(/\/+$/, '') || '/'
const localDir = process.cwd()
const manifestName = '.deploy-manifest.json'
const dryRun = process.env.FTP_DRY_RUN === '1'

const skipDirNames = new Set([
  'node_modules',
  'vendor',
  'frontend',
  '.github',
  '.cursor',
  'tests',
  '.phpunit.cache',
  '.git',
])

function isExcluded(rel) {
  const parts = rel.split('/')
  const base = parts[parts.length - 1]
  if (base.startsWith('.git') || base === '.env' || base.startsWith('.env.')) return true
  if (base === 'phpunit.xml' || base === '.phpunit.result.cache') return true
  if (rel === 'cron/error_log') return true
  if (parts.some((part) => skipDirNames.has(part))) return true
  const storageAt = parts.indexOf('storage')
  if (storageAt >= 0 && ['logs', 'cache', 'locks'].includes(parts[storageAt + 1])) return true
  return false
}

async function collectFiles(dir, relBase = '') {
  const entries = await readdir(dir, { withFileTypes: true })
  const files = []
  for (const entry of entries) {
    const rel = relBase ? `${relBase}/${entry.name}` : entry.name
    if (isExcluded(rel)) continue
    const full = join(dir, entry.name)
    if (entry.isDirectory()) {
      files.push(...await collectFiles(full, rel))
    } else if (entry.isFile()) {
      files.push({ rel, full })
    }
  }
  return files
}

async function sha1(file) {
  const data = await readFile(file)
  return createHash('sha1').update(data).digest('hex')
}

async function loadFtp() {
  const moduleDir = process.env.FTP_MODULE_DIR
  if (!moduleDir) {
    throw new Error('FTP_MODULE_DIR is required')
  }
  const entry = pathToFileURL(join(moduleDir, 'basic-ftp', 'dist', 'index.js')).href
  return import(entry)
}

async function connect(ftp, verbose = false) {
  const client = new ftp.Client(45000)
  client.ftp.verbose = verbose
  client.ftp.ipFamily = 4
  // Force data connection to connect to the control host IP rather than internal/NAT IP returned by PASV
  client.prepareTransfer = ftp.enterPassiveModeIPv4_forceControlHostIP || ftp.enterPassiveModeIPv4

  // Attempt FTPS (AUTH TLS) first to encrypt data transfers against DPI/firewall inspection.
  // Falls back to unencrypted FTP if the server does not support TLS.
  try {
    await client.access({
      host: server,
      user: username,
      password,
      port: 21,
      secure: true,
      secureOptions: {
        rejectUnauthorized: false,
      },
    })
    return client
  } catch (err) {
    console.log(`FTPS connection failed (${err.message}), falling back to plain FTP...`)
    const fallback = new ftp.Client(45000)
    fallback.ftp.verbose = verbose
    fallback.ftp.ipFamily = 4
    fallback.prepareTransfer = ftp.enterPassiveModeIPv4_forceControlHostIP || ftp.enterPassiveModeIPv4
    await fallback.access({
      host: server,
      user: username,
      password,
      port: 21,
      secure: false,
    })
    return fallback
  }
}

async function readManifest(client) {
  const temp = join(tmpdir(), manifestName)
  try {
    await client.downloadTo(temp, posix.join(serverDir, manifestName))
    return JSON.parse(await readFile(temp, 'utf8'))
  } catch (error) {
    const message = String(error && error.message ? error.message : error)
    if (message.includes('550') || /not found|no such file/i.test(message)) {
      return {}
    }
    throw error
  }
}

async function purgeServerBloat(client) {
  console.log('Running pre-upload cleanup to free server disk space...')
  let freedCount = 0

  const targets = [
    posix.join(serverDir, 'vendor.zip'),
    posix.join(serverDir, 'error_log'),
    posix.join(serverDir, 'cron', 'error_log'),
    posix.join(serverDir, 'public', 'error_log'),
    posix.join(serverDir, 'deploy.token'),
    posix.join(serverDir, 'public', 'deploy.token'),
  ]

  for (const target of targets) {
    try {
      await client.remove(target)
      console.log(`[cleanup] Removed: ${target}`)
      freedCount++
    } catch {}
  }

  // Storage logs cleanup (files larger than 1MB or error_log)
  try {
    const logDir = posix.join(serverDir, 'storage', 'logs')
    const list = await client.list(logDir)
    for (const item of list) {
      if (item.isFile && (item.name.endsWith('.log') || item.name.includes('error_log'))) {
        if (item.size > 1024 * 1024) {
          try {
            await client.remove(posix.join(logDir, item.name))
            console.log(`[cleanup] Removed log: ${item.name} (${Math.round(item.size / 1024)} KB)`)
            freedCount++
          } catch {}
        }
      }
    }
  } catch {}

  // Attempt to purge cPanel .trash if accessible
  try {
    const trashItems = await client.list('/.trash')
    for (const item of trashItems) {
      try {
        if (item.isFile) {
          await client.remove(posix.join('/.trash', item.name))
          freedCount++
        }
      } catch {}
    }
    if (trashItems.length > 0) {
      console.log(`[cleanup] Purged items from cPanel .trash`)
    }
  } catch {}

  console.log(`Pre-upload cleanup finished (${freedCount} files cleaned).`)
}

async function uploadFile(client, file) {
  const remoteDir = posix.dirname(file.rel)
  const remoteParent = remoteDir === '.' ? serverDir : posix.join(serverDir, remoteDir)
  await client.ensureDir(remoteParent)
  const filename = posix.basename(file.rel)

  try {
    await client.uploadFrom(file.full, filename)
  } catch (err) {
    // If upload failed, the remote file may be write-protected (e.g., chmod 0444) or locked.
    // Try to ensure write permissions or remove the old file before re-attempting.
    try {
      await client.send(`SITE CHMOD 0644 ${filename}`)
    } catch {}
    try {
      await client.remove(filename)
    } catch {}
    throw err
  }
}

async function main() {
  if (!server || !username || !password) {
    throw new Error('FTP_SERVER, FTP_USERNAME, and FTP_PASSWORD are required')
  }

  const files = await collectFiles(localDir)
  if (files.length === 0) {
    throw new Error('No files to deploy')
  }

  const hashed = []
  for (const file of files) {
    hashed.push({ ...file, hash: await sha1(file.full) })
  }

  if (dryRun) {
    console.log(`Dry run: ${hashed.length} files would be considered for ${serverDir}`)
    return
  }

  console.log('Using classic PASV for FTP data connections')
  const ftp = await loadFtp()
  let client = await connect(ftp, true)
  let uploaded = 0
  let skipped = 0

  try {
    await purgeServerBloat(client)
    if (client.closed) client = await connect(ftp)

    const manifest = await readManifest(client)
    if (client.closed) client = await connect(ftp)
    client.ftp.verbose = false
    const nextManifest = {}

    for (const file of hashed) {
      nextManifest[file.rel] = file.hash
      if (manifest[file.rel] === file.hash) {
        skipped += 1
        continue
      }

      let lastError = null
      for (let attempt = 1; attempt <= 3; attempt++) {
        try {
          await uploadFile(client, file)
          uploaded += 1
          console.log(`uploaded ${file.rel}`)
          lastError = null
          break
        } catch (error) {
          lastError = error
          const resp = client.ftp && client.ftp.lastResponse ? `[FTP: ${client.ftp.lastResponse.code} ${client.ftp.lastResponse.message.trim()}]` : ''
          console.log(`retry ${attempt} for ${file.rel}: ${error.message} ${resp}`)
          try {
            client.close()
          } catch {}
          // Exponential backoff to prevent FTP server anti-hammering / connection resets
          await new Promise((resolve) => setTimeout(resolve, attempt * 2000))
          // Enable verbose logging on retry to capture FTP protocol exchanges
          client = await connect(ftp, attempt >= 2)
        }
      }
      if (lastError) throw lastError
    }

    const manifestPath = join(tmpdir(), manifestName)
    await writeFile(manifestPath, JSON.stringify(nextManifest))
    await client.ensureDir(serverDir)
    await client.uploadFrom(manifestPath, manifestName)
    console.log(`PASV deploy complete: ${uploaded} uploaded, ${skipped} unchanged`)
  } finally {
    try {
      client.close()
    } catch {}
  }
}

main().catch((error) => {
  const msg = String(error.message || error)
  console.error(msg)
  if (msg.includes('Disk quota exceeded') || msg.includes('553')) {
    console.error('\n======================================================')
    console.error('ACTION REQUIRED: cPanel Disk Quota Exceeded')
    console.error('The server rejected writes because your cPanel disk quota is 100% full.')
    console.error('To resolve this:')
    console.error('1. Log into your cPanel dashboard (e.g. shokatinia.ir:2083)')
    console.error('2. Open "File Manager", click "View Trash" and "Empty Trash"')
    console.error('3. Check "Disk Usage" in cPanel to find large directories (backups, email, logs)')
    console.error('4. Alternatively, request your hosting provider to increase your disk quota.')
    console.error('======================================================\n')
  }
  process.exit(1)
})
