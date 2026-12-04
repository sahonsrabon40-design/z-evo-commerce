/*
 * Deterministic UI check for the admin Media / Watermark / Flash Sale work.
 *
 * Static assertions only: read the real Blade/JS/route files and fail with a
 * list when a rule is missing. Prints MEDIA-MENU-UPLOAD-SPINNER-OK only when
 * every rule holds, so the goal contract can record a real PASS.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');

const files = {
  sidebar: 'resources/views/backEnd/layouts/partials/sidebar.blade.php',
  watermark: 'resources/views/backEnd/watermark/edit.blade.php',
  library: 'resources/views/backEnd/media/index.blade.php',
  addMedia: 'resources/views/backEnd/media/create.blade.php',
  productCreate: 'resources/views/backEnd/product/create.blade.php',
  picker: 'resources/views/backEnd/components/media-picker.blade.php',
  pickerJs: 'public/admin/assets/js/admin-media-picker.js',
  libraryJs: 'public/admin/assets/js/admin-library.js',
  routes: 'routes/web.php',
  mediaController: 'app/Http/Controllers/Admin/MediaController.php',
  productController: 'app/Http/Controllers/Admin/ProductController.php',
};

const source = {};
const failures = [];

function read(key) {
  if (!(key in source)) {
    try {
      source[key] = readFileSync(join(root, files[key]), 'utf8');
    } catch {
      source[key] = '';
      failures.push(`missing file: ${files[key]}`);
    }
  }

  return source[key];
}

function must(key, needle, label) {
  if (!read(key).includes(needle)) {
    failures.push(`${label}: ${files[key]} does not contain ${JSON.stringify(needle)}`);
  }
}

function mustNot(key, needle, label) {
  if (read(key).includes(needle)) {
    failures.push(`${label}: ${files[key]} still contains ${JSON.stringify(needle)}`);
  }
}

// Sidebar: Media parent with two children, and three arrow submenus.
must('sidebar', 'data-menu="media"', 'media arrow submenu');
must('sidebar', 'data-menu="watermark"', 'watermark arrow submenu');
must('sidebar', 'data-menu="flash-sale"', 'flash sale arrow submenu');
must('sidebar', "route('admin.media.index')", 'media library child');
must('sidebar', "route('admin.media.create')", 'add media child');
must('sidebar', 'menu-toggle', 'submenu toggle');

// Watermark page: keep the type card title, drop the extra subtitles.
must('watermark', 'Watermark type', 'watermark type title');
mustNot('watermark', 'One watermark for the shop', 'watermark page subtitle');
mustNot('watermark', 'PNG with transparency works best', 'watermark image note');
mustNot('watermark', 'Text and image can never be active together', 'watermark exclusivity note');

// Media library: clean header, no upload form, busy form for bulk delete.
mustNot('library', 'Click an image for its attachment details', 'library subtitle');
mustNot('library', 'admin.media.store', 'library upload form');
must('library', "route('admin.media.create')", 'library add-media link');
must('library', 'data-busy-form', 'bulk delete busy form');
must('library', 'spinner-border', 'bulk delete spinner markup');

// Add Media page: upload form with a watermark choice and busy state.
must('addMedia', 'name="watermark"', 'add-media watermark choice');
must('addMedia', 'data-busy-form', 'add-media busy form');
must('addMedia', "route('admin.media.store')", 'add-media upload endpoint');

// Product form: main image from the library, no gallery subtitle.
must('productCreate', 'main_media_id', 'product main image picker');
mustNot('productCreate', 'Library images are appended to the product gallery', 'product gallery subtitle');
must('productController', 'main_media_id', 'product controller main image');
must('mediaController', 'public function create()', 'media create action');
must('routes', "admin.media.create", 'add media route');

// Shared picker: recent 20 images and an upload-time watermark choice.
must('picker', 'data-media-recent', 'picker recent count');
must('picker', 'data-media-watermark', 'picker watermark flag');
must('pickerJs', 'watermark', 'picker upload watermark');
must('pickerJs', 'data-media-recent', 'picker recent limit');
must('libraryJs', 'spinner-border', 'busy spinner class');

if (failures.length > 0) {
  console.error('UI check failed:');
  failures.forEach((line) => console.error(`- ${line}`));
  process.exit(1);
}

console.log('MEDIA-MENU-UPLOAD-SPINNER-OK');
