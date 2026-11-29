import {ensureBrowser} from '@remotion/renderer';

/** Caption deployment: browser diunduh saat instalasi agar request PHP tidak perlu menulis ke node_modules. */
await ensureBrowser({logLevel: 'info'});
process.stdout.write('Browser Remotion siap\n');
