/*
 * Static contract check for the shared media picker.
 *
 * Every admin form that stores a primary image must use the shared
 * <x-admin.media-picker> component and must not post a raw image file input.
 * The picker itself must show the newest 15 library rows and expose the
 * "Use selected" action plus the local-upload tab with its watermark toggle.
 *
 * Prints PICKER-FORMS-STATIC-OK only when every rule holds; otherwise it
 * prints each violation and exits 1.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const errors = [];

function read(relative) {
  try {
    return readFileSync(join(root, relative), 'utf8');
  } catch (error) {
    errors.push(`missing file: ${relative}`);
    return '';
  }
}

// file, picker field names that must be present, minimum picker count.
const forms = [
  ['resources/views/backEnd/product/create.blade.php', ['main_media_id', 'media_ids'], 2],
  ['resources/views/backEnd/product/edit.blade.php', ['main_media_id', 'media_ids'], 2],
  ['resources/views/backEnd/variants/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/variants/edit.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/banner/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/banner/edit.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/brand/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/brand/edit.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/campaign/create.blade.php', ['image_one_media', 'image_two_media', 'image_three_media', 'media_ids'], 4],
  ['resources/views/backEnd/campaign/edit.blade.php', ['image_one_media', 'image_two_media', 'image_three_media', 'media_ids'], 4],
  ['resources/views/backEnd/category/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/category/edit.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/flash-sale/create.blade.php', ['banner_image_media'], 1],
  ['resources/views/backEnd/flash-sale/edit.blade.php', ['banner_image_media'], 1],
  ['resources/views/backEnd/homepage/collections/create.blade.php', ['banner_image_media'], 1],
  ['resources/views/backEnd/homepage/collections/edit.blade.php', ['banner_image_media'], 1],
  ['resources/views/backEnd/landing-pages/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/landing-pages/edit.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/promo-banner/create.blade.php', ['image_media'], 1],
  ['resources/views/backEnd/promo-banner/edit.blade.php', ['image_media'], 1],
];

// A direct image upload field, as opposed to a document or video upload.
const imageFileInput = /<input[^>]*type="file"[^>]*name="(image|image\[\]|new_image[^"]*|variant_image[^"]*|banner|banner_image|image_one|image_two|image_three|main_image)"/i;
const lateImageFileInput = /<input[^>]*name="(image|image\[\]|new_image[^"]*|variant_image[^"]*|banner|banner_image|image_one|image_two|image_three|main_image)"[^>]*type="file"/i;

for (const [file, fields, minPickers] of forms) {
  const source = read(file);

  if (!source) {
    continue;
  }

  const pickerCount = (source.match(/x-admin\.media-picker/g) || []).length;

  if (pickerCount < minPickers) {
    errors.push(`${file}: expected at least ${minPickers} shared picker(s), found ${pickerCount}`);
  }

  for (const field of fields) {
    if (!source.includes(`name="${field}"`)) {
      errors.push(`${file}: missing picker field "${field}"`);
    }
  }

  if (imageFileInput.test(source) || lateImageFileInput.test(source)) {
    errors.push(`${file}: still posts a direct image file input`);
  }
}

// Shared component defaults: 15 rows, watermark default from the setting.
const component = read('resources/views/backEnd/components/media-picker.blade.php');
if (!component.includes('data-media-recent="15"')) {
  errors.push('media-picker.blade.php: data-media-recent is not 15');
}
if (!component.includes('data-media-watermark')) {
  errors.push('media-picker.blade.php: missing data-media-watermark default');
}
for (const copy of ['data-media-recent="15"', 'data-media-watermark', 'data-media-picker-open', 'data-media-picker-selected']) {
  if (!component.includes(copy)) {
    errors.push(`media-picker.blade.php: missing "${copy}"`);
  }
}

// Picker JS: newest-15 default, selection, upload tab, watermark choice.
const js = read('public/admin/assets/js/admin-media-picker.js');
for (const copy of ["|| '15'", 'Use selected', 'data-media-tab="upload"', 'data-media-upload-watermark', 'data-media-upload-input', 'data-media-confirm']) {
  if (!js.includes(copy)) {
    errors.push(`admin-media-picker.js: missing "${copy}"`);
  }
}

// Endpoint and server-side resolution.
const mediaController = read('app/Http/Controllers/Admin/MediaController.php');
if (!mediaController.includes("input('limit', 15)")) {
  errors.push('MediaController.php: picker limit default is not 15');
}

const storeService = read('app/Services/MediaStoreService.php');
if (!storeService.includes('public static function ids(')) {
  errors.push('MediaStoreService.php: missing ids() normaliser');
}

const mediaItem = read('app/Models/MediaItem.php');
if (!mediaItem.includes('public static function idForPath(')) {
  errors.push('MediaItem.php: missing idForPath()');
}

const productController = read('app/Http/Controllers/Admin/ProductController.php');
if (!productController.includes('MediaStoreService::ids')) {
  errors.push('ProductController.php: gallery string ids are not normalised');
}
if (productController.includes("'media_ids' => 'nullable|array'")) {
  errors.push('ProductController.php: media_ids still rejects the comma-separated picker value');
}

const variantController = read('app/Http/Controllers/Admin/VariantController.php');
if (!variantController.includes("'image_media'")) {
  errors.push('VariantController.php: missing image_media validation');
}

const categoryController = read('app/Http/Controllers/Admin/CategoryController.php');
if (!categoryController.includes("'image_media'") || !categoryController.includes('MediaStoreService::pathForId')) {
  errors.push('CategoryController.php: picker id is not resolved to a path');
}

const flashController = read('app/Http/Controllers/Admin/FlashSaleController.php');
if (!flashController.includes("'banner_image_media'") || !flashController.includes('MediaStoreService::pathForId')) {
  errors.push('FlashSaleController.php: picker id is not resolved to a path');
}

const promoController = read('app/Http/Controllers/Admin/PromoBannerController.php');
if (!promoController.includes("'image_media'") || !promoController.includes('MediaStoreService::pathForId')) {
  errors.push('PromoBannerController.php: picker id is not resolved to a path');
}

const campaignController = read('app/Http/Controllers/Admin/CampaignController.php');
if (!campaignController.includes('MediaStoreService::ids') || !campaignController.includes("'media_ids'")) {
  errors.push('CampaignController.php: review images from the library are not handled');
}

if (errors.length > 0) {
  console.error('PICKER-FORMS-STATIC-FAIL');
  for (const error of errors) {
    console.error(' - ' + error);
  }
  process.exit(1);
}

console.log('PICKER-FORMS-STATIC-OK');
