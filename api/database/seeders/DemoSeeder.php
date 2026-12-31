<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Semeia a partir de contracts/fixtures/orders.json. Só roda com o banco vazio:
 * reiniciar o contêiner nunca zera estoque nem pedidos.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (User::query()->exists()) {
            return;
        }

        $path = config('orders.fixtures_path');
        if (! is_readable($path)) {
            throw new RuntimeException("Fixture não encontrada: {$path}");
        }
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            $password = Hash::make(config('orders.demo_password'));
            foreach ($data['users'] as $u) {
                User::create(['public_id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'password' => $password]);
            }

            foreach ($data['customers'] as $c) {
                Customer::create(['public_id' => $c['id'], 'name' => $c['name'], 'city' => $c['city']]);
            }

            foreach ($data['products'] as $p) {
                Product::create([
                    'public_id' => $p['id'], 'sku' => $p['sku'], 'name' => $p['name'],
                    'price_cents' => $p['priceCents'], 'stock' => $p['stock'], 'low_stock_threshold' => $p['lowStockThreshold'],
                ]);
            }

            $productIds = Product::query()->pluck('id', 'public_id');
            $customerIds = Customer::query()->pluck('id', 'public_id');
            $maxNumber = 0;

            foreach ($data['orders'] as $o) {
                $number = (int) substr($o['number'], 4);
                $maxNumber = max($maxNumber, $number);
                // forceFill: created_at não é preenchível em massa, mas a data do fixture precisa ser preservada.
                $order = (new Order)->forceFill([
                    'public_id' => $o['id'],
                    'number' => $o['number'],
                    'customer_id' => $customerIds[$o['customer']['id']],
                    'status' => $o['status'],
                    'total_cents' => $o['totalCents'],
                    'created_by_name' => $o['events'][0]['actor'] ?? 'Sistema',
                    'created_at' => $o['createdAt'],
                    'updated_at' => $o['createdAt'],
                ]);
                $order->save();
                foreach ($o['items'] as $i) {
                    OrderItem::create([
                        'order_id' => $order->id,
                        'product_id' => $productIds[$i['productId']],
                        'sku' => $i['sku'], 'name' => $i['name'],
                        'quantity' => $i['quantity'], 'unit_price_cents' => $i['unitPriceCents'],
                    ]);
                }
                foreach ($o['events'] as $e) {
                    OrderEvent::create([
                        'order_id' => $order->id, 'type' => $e['type'], 'actor' => $e['actor'],
                        'note' => $e['note'], 'occurred_at' => $e['at'],
                    ]);
                }
            }

            DB::table('counters')->insert(['name' => 'order_number', 'value' => $maxNumber]);
        });
    }
}
