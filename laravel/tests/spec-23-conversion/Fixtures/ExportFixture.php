<?php

namespace Tests\Spec23\Fixtures;

use App\Models\Category;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Customer;
use App\Models\MetaPixel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\StorageObject;
use App\Models\User;
use App\Services\LegacyImport\LegacyTables;
use App\Services\LegacyImport\TableSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A small fake Supabase export (spec 23 §5.2) for the importer tests. It builds a valid graph
 * with the factories, writes it out the way the export script does (CSV with `\N` for NULL,
 * legacy bucket names, `$2b$` password hashes, `v1:` sealed Meta tokens, manifest.json), and
 * then empties the tables the importer needs empty, so the test can import it back.
 */
final class ExportFixture
{
    /** A bcrypt hash made by the legacy Node `bcrypt` package for LEGACY_PASSWORD. */
    public const LEGACY_HASH = '$2b$10$wlTJV4fhyr5DLxEti.9S6.Q/1CAM2rTQdNY3n117LAfTmGAO7tMvS';

    public const LEGACY_PASSWORD = 'Legacy-Fixture-Pass-1';

    /** The legacy META_TOKEN_ENCRYPTION_KEY used for the fixture (32 bytes of 0x07, base64). */
    public const LEGACY_KEY = 'BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc=';

    public const PIXEL_ID = '11111111-1111-4111-8111-111111111111';

    /** Produced by the real backend/src/lib/secretBox.ts for LEGACY_TOKEN with aad meta_pixels:PIXEL_ID. */
    public const LEGACY_SEALED = 'v1:i5F1a6f7fNP06LwI:SQ4vZf19UFlZLfFgTh2rKg==:LOk+hzksvC5I+gRXoWonGPODqYFjSZ/XJg==';

    public const LEGACY_TOKEN = 'EAAB-legacy-token-fixture';

    private const LEGACY_BUCKETS = ['public' => 'product-images', 'private' => 'payment-proofs'];

    /** @return array{order: string, admin: string, manager: string} ids of rows the tests look at */
    public static function build(string $dir): array
    {
        @mkdir($dir.'/files', 0777, true);

        $division = (string) Str::uuid();
        $district = (string) Str::uuid();
        DB::table('geo_divisions')->insert(['id' => $division, 'pcode' => 'BD99', 'name' => 'Fixture Division']);
        DB::table('geo_districts')->insert(['id' => $district, 'pcode' => 'BD9999', 'name' => 'Fixture District', 'division_id' => $division]);
        DB::table('geo_upazilas')->insert(['id' => (string) Str::uuid(), 'pcode' => 'BD99999999', 'name' => 'Fixture Upazila', 'district_id' => $district, 'division_id' => $division]);

        $admin = User::factory()->admin()->create(['password_hash' => self::LEGACY_HASH]);
        $manager = User::factory()->create(['password_hash' => self::LEGACY_HASH, 'created_by' => $admin->id]);

        // A staff grant: granted_by is NOT NULL, so the importer must load it in the first pass.
        DB::table('user_permissions')->insert(['id' => (string) Str::uuid(), 'user_id' => $manager->id, 'permission_key' => 'order.update', 'granted_by' => $admin->id]);

        $parent = Category::factory()->create(['created_by' => $admin->id]);
        $child = Category::factory()->create(['parent_id' => $parent->id]);
        $product = Product::factory()->create(['category_id' => $child->id, 'created_by' => $manager->id]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'sku' => 'FIX-1']);

        $imageFile = 'products/'.self::uuid().'.webp';
        $proofFile = 'payment-proofs/'.self::uuid().'.webp';
        $imageObject = self::storedFile($dir, 'public', $imageFile, 'image-bytes-'.str_repeat('a', 40), $admin->id);
        $proofObject = self::storedFile($dir, 'private', $proofFile, 'proof-bytes-'.str_repeat('b', 40), null);

        ProductImage::factory()->primary()->create([
            'product_id' => $product->id,
            'storage_object_id' => $imageObject->id,
            'storage_path' => 'https://legacy.example/storage/v1/object/public/product-images/'.$imageFile,
        ]);

        $coupon = Coupon::factory()->create(['usage_count' => 1]);
        $order = Order::factory()->cod()->create([
            'customer_id' => Customer::factory()->registered()->create()->id,
            'coupon_id' => $coupon->id,
            'coupon_code' => $coupon->code,
            'discount_type' => 'FIXED_AMOUNT',
            'subtotal' => '1000.00',
            'discount_amount' => '100.00',
            'shipping_amount' => '60.00',
            'total_amount' => '960.00',
            'payment_proof_object_id' => $proofObject->id,
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_id' => $product->id]);
        Shipment::factory()->create(['order_id' => $order->id]);
        CouponUsage::factory()->create(['coupon_id' => $coupon->id, 'order_id' => $order->id, 'customer_id' => $order->customer_id, 'discount_amount' => '100.00']);

        $pixel = MetaPixel::factory()->create(['created_by' => $admin->id]);
        DB::table('meta_pixels')->where('id', $pixel->id)->update(['id' => self::PIXEL_ID]);
        // The token is saved through the model, as the app does: the cast seals it with APP_KEY.
        MetaPixel::query()->findOrFail(self::PIXEL_ID)->update(['access_token_ciphertext' => self::LEGACY_TOKEN]);

        self::dump($dir);
        self::emptyTargets();

        return ['order' => $order->id, 'admin' => $admin->id, 'manager' => $manager->id];
    }

    public static function uuid(): string
    {
        return (string) Str::uuid();
    }

    private static function storedFile(string $dir, string $label, string $path, string $bytes, ?string $uploader): StorageObject
    {
        $legacy = self::LEGACY_BUCKETS[$label];
        $file = "{$dir}/files/{$legacy}/{$path}";
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $bytes);

        return StorageObject::factory()->create([
            'bucket' => $label,
            'object_path' => $path,
            'visibility' => strtoupper($label),
            'byte_size' => strlen($bytes),
            'checksum_sha256' => hash('sha256', $bytes),
            'uploaded_by' => $uploader,
        ]);
    }

    /** Writes manifest.json and one CSV per table, like scripts/legacy-export. */
    private static function dump(string $dir): void
    {
        $schema = new TableSchema;
        $manifest = ['tables' => [], 'money' => []];

        foreach (LegacyTables::ORDER as $table) {
            if (in_array($table, LegacyTables::OPTIONAL, true) && ! DB::table($table)->exists()) {
                continue; // left out, as the export may
            }

            $columns = array_keys(array_filter($schema->columns($table), fn ($c) => ! $c['generated']));
            $handle = fopen("{$dir}/{$table}.csv", 'wb');
            fputcsv($handle, $columns, ',', '"', '');

            $rows = DB::table($table)->orderByRaw('1')->get();
            foreach ($rows as $row) {
                $out = [];
                foreach ($columns as $name) {
                    $out[] = self::legacyValue($table, $name, $row);
                }
                fputcsv($handle, $out, ',', '"', '');
            }
            fclose($handle);

            $manifest['tables'][$table] = ['rows' => $rows->count()];
        }

        foreach (LegacyTables::MONEY as $key) {
            [$table, $column] = explode('.', $key);
            $manifest['money'][$key] = (string) DB::table($table)->selectRaw("COALESCE(SUM({$column}), 0) AS s")->value('s');
        }

        file_put_contents("{$dir}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private static function legacyValue(string $table, string $column, object $row): string
    {
        $value = $row->{$column};

        if ($value === null) {
            return '\N';
        }

        if ($table === 'users' && $column === 'password_hash') {
            return $value;
        }

        if ($table === 'storage_objects' && $column === 'bucket') {
            return self::LEGACY_BUCKETS[$value];
        }

        if ($table === 'meta_pixels' && $column === 'access_token_ciphertext') {
            return self::LEGACY_SEALED;
        }

        return (string) $value;
    }

    /** Leaves the database as `migrate` does: seeded reference rows stay, everything else goes. */
    private static function emptyTargets(): void
    {
        Schema::disableForeignKeyConstraints();

        foreach (LegacyTables::mustBeEmpty() as $table) {
            DB::table($table)->delete();
        }

        Schema::enableForeignKeyConstraints();
    }
}
