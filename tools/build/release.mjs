import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { constants } from 'node:fs';
import { copyFile, lstat, mkdir, mkdtemp, readFile, readdir, rm, writeFile } from 'node:fs/promises';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { releaseZip } from './release-zip.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const slug = 'appointbridge';
const assets = ['admin.css', 'admin.js', 'block.js', 'public.css', 'public.js'];
const releaseDocs = ['LICENSE.txt', 'THIRD-PARTY-NOTICES.txt'];
const allowedAutoload = /^(?:autoload_(?:classmap|namespaces|psr4|real|static)|ClassLoader|InstalledVersions|installed|platform_check)\.php$|^installed\.json$|^LICENSE$/;
const { values } = parseArgs({
  options: {
    php: { type: 'string', default: 'php' },
    composer: { type: 'string' },
    candidate: { type: 'string', default: '2' },
    'out-dir': { type: 'string' },
  },
});

const json = async (dir, path) => JSON.parse(await readFile(join(dir, path), 'utf8'));
const digest = (value) => createHash('sha256').update(value).digest('hex');
const versionLine = (text, name) => text.match(new RegExp('^[ \\t*]*' + name + ':[ \\t]*([^\\r\\n]+)', 'm'))?.[1].trim();

const pkg = await json(root, 'package.json');
const npmLock = await json(root, 'package-lock.json');
const currentBuildTool = await json(root, 'node_modules/esbuild/package.json');
const composerManifest = await json(root, 'composer.json');
const composerLock = await json(root, 'composer.lock');
const block = await json(root, 'blocks/booking/block.json');
const main = await readFile(join(root, 'appointbridge.php'), 'utf8');
const readme = await readFile(join(root, 'readme.txt'), 'utf8');
const version = versionLine(main, 'Version');
if (!version || !/^\d+\.\d+\.\d+(?:-rc\.\d+)?$/.test(version)
  || [versionLine(readme, 'Stable tag'), pkg.version, npmLock.version, block.version].some((entry) => entry !== version)) {
  throw new Error('Align the plugin, block, WordPress readme, and npm versions before packaging.');
}
if (currentBuildTool.version !== npmLock.packages['node_modules/esbuild']?.version) {
  throw new Error('Run npm ci to install the locked frontend build tool.');
}
if (composerLock.packages.length !== 0) {
  throw new Error('A new runtime dependency requires review of the package allowlist and notices.');
}
if (!values.composer) {
  throw new Error('Pass --composer /path/to/composer.phar.');
}
if (!/^[1-9][0-9]{0,2}$/.test(values.candidate)) {
  throw new Error('Pass a candidate number between 1 and 999.');
}

const php = values.php.includes('/') || values.php.includes('\\') ? resolve(values.php) : values.php;
const composer = resolve(values.composer);
const work = resolve(root, 'dist');
const out = values['out-dir'] ? resolve(values['out-dir']) : work;
await mkdir(work, { recursive: true });
if (!(await lstat(work)).isDirectory()) {
  throw new Error('The release staging root must be a real directory.');
}
const stage = await mkdtemp(join(work, '.release-'));

async function files(dir, allowed) {
  const result = [];
  for (const name of await readdir(dir)) {
    if (!/^[A-Za-z0-9][A-Za-z0-9._-]*$/.test(name)) {
      throw new Error('Unexpected name in a release input directory.');
    }
    const path = join(dir, name);
    const stat = await lstat(path);
    if (stat.isDirectory()) {
      result.push(...(await files(path, allowed)).map((child) => `${name}/${child}`));
    } else if (stat.isFile() && allowed.test(name)) {
      result.push(name);
    } else {
      throw new Error(`Unexpected release input ${name}.`);
    }
  }
  return result.sort();
}

async function copy(path) {
  const source = join(root, path);
  const destination = join(stage, path);
  if (!(await lstat(source)).isFile()) {
    throw new Error(`Expected a regular input file ${path}.`);
  }
  await mkdir(dirname(destination), { recursive: true });
  await copyFile(source, destination, constants.COPYFILE_EXCL);
}

async function writeReleaseFile(path, data) {
  try {
    await writeFile(path, data, { flag: 'wx' });
  } catch (error) {
    if (error.code !== 'EEXIST') throw error;
    if (!(await lstat(path)).isFile() || !(await readFile(path)).equals(data)) {
      throw new Error(`A different artifact already exists at ${path}. Choose a fresh output directory.`);
    }
  }
}

try {
  const source = (await files(join(root, 'src'), /^[A-Z][A-Za-z0-9]*\.php$/)).map((path) => `src/${path}`);
  const frontend = (await files(join(root, 'frontend'), /\.(?:ts|tsx|css)$/)).map((path) => `frontend/${path}`);
  const runtime = ['appointbridge.php', 'uninstall.php', 'readme.txt', 'blocks/booking/block.json', ...releaseDocs, ...source];
  await Promise.all([...runtime, ...frontend, 'tools/build/frontend.mjs', 'composer.json', 'composer.lock'].map(copy));

  execFileSync(process.execPath, [join(stage, 'tools/build/frontend.mjs')], { cwd: stage, stdio: 'inherit' });
  if (JSON.stringify(await files(join(stage, 'build'), /^[a-z]+\.(?:css|js)$/)) !== JSON.stringify(assets)) {
    throw new Error('The frontend build did not produce the expected five runtime assets.');
  }
  // Keep host Composer settings, credentials, and caches out of this build.
  const composerEnvironment = Object.fromEntries(
    Object.entries(process.env).filter(([key]) => !/^composer(?:_|$)/i.test(key)),
  );
  execFileSync(php, [
    composer, 'install', '--no-dev', '--no-plugins', '--no-scripts', '--no-interaction', '--classmap-authoritative',
  ], {
    cwd: stage,
    stdio: 'inherit',
    env: {
      ...composerEnvironment,
      COMPOSER: 'composer.json',
      COMPOSER_HOME: join(stage, 'composer-home'),
      COMPOSER_CACHE_DIR: join(stage, 'composer-cache'),
      COMPOSER_VENDOR_DIR: join(stage, 'vendor'),
      COMPOSER_DISABLE_NETWORK: '1',
      COMPOSER_ROOT_VERSION: version,
    },
  });
  const vendorRoot = join(stage, 'vendor');
  const composerFiles = await files(join(vendorRoot, 'composer'), allowedAutoload);
  if ((await readdir(vendorRoot)).sort().join(',') !== 'autoload.php,composer'
    || !(await lstat(join(vendorRoot, 'autoload.php'))).isFile()
    || composerFiles.some((path) => path.includes('/')) || !composerFiles.includes('LICENSE')
    || (await json(stage, 'vendor/composer/installed.json')).packages.length !== 0) {
    throw new Error('The production autoloader inventory contains unexpected dependencies.');
  }

  const vendor = ['autoload.php', ...composerFiles.map((path) => `composer/${path}`)];
  const list = [...runtime, ...assets.map((asset) => `build/${asset}`), ...vendor.map((path) => `vendor/${path}`)].sort();
  const entries = await Promise.all(list.map(async (path) => ({
    path: `${slug}/${path}`,
    // Use the repository's canonical LF text regardless of checkout newline settings.
    data: Buffer.from((await readFile(join(stage, path), 'utf8')).replaceAll('\r\n', '\n')),
  })));
  const { name, description, type, license, require: requirements, autoload } = composerManifest;
  entries.push({
    path: `${slug}/composer.json`,
    data: Buffer.from(JSON.stringify({ name, description, type, license, require: requirements, autoload }, null, 2) + '\n'),
  });
  entries.sort((left, right) => Buffer.compare(Buffer.from(left.path), Buffer.from(right.path)));
  if (entries.length >= 65535 || entries.reduce((total, entry) => total + entry.data.length, 0) > 64 * 1024 * 1024) {
    throw new Error('The release inventory exceeds the supported archive size.');
  }
  const archive = releaseZip(entries);
  const candidate = `rc.${values.candidate}`;
  const filename = `${slug}-${version}-${candidate}.zip`;
  const inventory = {
    archive: filename,
    version,
    candidate,
    bytes: archive.length,
    sha256: digest(archive),
    files: entries.map(({ path, data }) => ({ path, bytes: data.length, sha256: digest(data) })),
  };
  await mkdir(out, { recursive: true });
  await writeReleaseFile(join(out, filename), archive);
  await writeReleaseFile(join(out, filename.replace(/\.zip$/, '.inventory.json')), Buffer.from(JSON.stringify(inventory, null, 2) + '\n'));
  console.log(`${join(out, filename)}\n${entries.length} files, ${archive.length} bytes, SHA-256 ${inventory.sha256}`);
} finally {
  if (dirname(stage) === work && basename(stage).startsWith('.release-')) {
    await rm(stage, { recursive: true });
  }
}
