
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const devToolsDir = path.resolve(here, '..');
const projectRoot = path.resolve(devToolsDir, '..');

const eslintBin = path.join(
  devToolsDir,
  'node_modules',
  'eslint',
  'bin',
  'eslint.js'
);

const configFile = path.join(projectRoot, 'eslint.plugin.config.js');

const result = spawnSync(
  process.execPath,
  [
    eslintBin,
    '--config',
    configFile,
    'wp-content/plugins/wp-consent-manager/**/*.js',
  ],
  {
    cwd: projectRoot,
    stdio: 'inherit',
    windowsHide: true,
  }
);

if (result.error) {
  console.error('Не удалось запустить ESLint:', result.error.message);
  process.exit(2);
}

process.exitCode = result.status ?? 2;
