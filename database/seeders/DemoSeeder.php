<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Fake data only. Safe to run again: it removes the old demo rows first. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('leave_requests')->delete();
        DB::table('leave_balances')->delete();
        DB::table('leave_types')->delete();
        DB::table('users')->where('email', 'like', '%@demo.test')->delete();

        $now = now();
        $today = Carbon::today('Asia/Yangon');
        $password = Hash::make('password');

        $user = function (string $name, string $email, string $role, int $company, ?int $supervisor = null) use ($now, $password): int {
            return DB::table('users')->insertGetId([
                'name' => $name, 'email' => $email, 'password' => $password,
                'role' => $role, 'company_id' => $company, 'supervisor_id' => $supervisor,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        };

        // Company 1: HR, a supervisor with two employees, and one employee reporting to HR.
        $hr = $user('Hla Hla (HR)', 'hr@demo.test', 'HR', 1);
        $ko = $user('Ko Ko (Supervisor)', 'ko@demo.test', 'SUP', 1, $hr);
        $mg = $user('Mg Mg (Employee)', 'mgmg@demo.test', 'EMP', 1, $ko);
        $ma = $user('Ma Ma (Employee)', 'mama@demo.test', 'EMP', 1, $ko);
        $su = $user('Su Su (Employee)', 'susu@demo.test', 'EMP', 1, $hr);
        // Company 2 exists to prove that company 1 can never see it.
        $otherHr = $user('Other Co HR', 'otherhr@demo.test', 'HR', 2);
        $other = $user('Other Co (Employee)', 'other@demo.test', 'EMP', 2, $otherHr);

        $types = [];
        foreach ([1, 2] as $company) {
            foreach ([['Annual Leave', 1], ['Casual Leave', 1], ['Medical Leave', 1], ['Unpaid Leave', 0]] as [$name, $paid]) {
                $types[$company][$name] = DB::table('leave_types')->insertGetId([
                    'company_id' => $company, 'name' => $name, 'is_paid' => $paid,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $expires = $today->copy()->endOfYear()->toDateString();
        $balance = function (int $userId, int $company, string $type, float $entitled, float $taken) use ($types, $expires, $now): void {
            DB::table('leave_balances')->insert([
                'user_id' => $userId, 'leave_type_id' => $types[$company][$type],
                'entitled' => $entitled, 'taken' => $taken, 'remaining' => $entitled - $taken,
                'expires_on' => $expires, 'created_at' => $now, 'updated_at' => $now,
            ]);
        };

        // [user, company, Annual taken, Casual taken, Medical taken, Unpaid taken]
        $rows = [
            [$mg, 1, 4, 6, 2, 2],   // Mg Mg has used ALL casual leave: remaining = 0 (the zero-balance case)
            [$ma, 1, 9, 1, 0, 0],
            [$su, 1, 0, 2, 3, 0],
            [$ko, 1, 1, 0, 0, 0],
            [$hr, 1, 2, 0, 0, 0],
            [$other, 2, 5, 0, 0, 0],
            [$otherHr, 2, 0, 0, 0, 0],
        ];
        foreach ($rows as [$id, $company, $annual, $casual, $medical, $unpaid]) {
            $balance($id, $company, 'Annual Leave', 10, $annual);
            $balance($id, $company, 'Casual Leave', 6, $casual);
            $balance($id, $company, 'Medical Leave', 30, $medical);
            $balance($id, $company, 'Unpaid Leave', 10, $unpaid);
        }

        $request = function (int $userId, int $company, string $type, Carbon $from, Carbon $to, float $days, string $status, ?string $relieving = null, ?Carbon $created = null) use ($types, $now): void {
            DB::table('leave_requests')->insert([
                'user_id' => $userId, 'leave_type_id' => $types[$company][$type],
                'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
                'days' => $days, 'status' => $status, 'relieving_name' => $relieving,
                'created_at' => $created ?? $now, 'updated_at' => $now,
            ]);
        };

        $request($mg, 1, 'Annual Leave', $today->copy(), $today->copy()->addDays(2), 3, 'approved', 'Ma Ma');
        $request($ma, 1, 'Casual Leave', $today->copy()->addDays(3), $today->copy()->addDays(3), 1, 'pending', null, $now->copy()->subDays(5));
        $request($ma, 1, 'Annual Leave', $today->copy()->addDays(14), $today->copy()->addDays(16), 3, 'pending', null, $now->copy()->subDay());
        $request($su, 1, 'Medical Leave', $today->copy()->subDay(), $today->copy()->addDay(), 3, 'approved');
        $request($mg, 1, 'Unpaid Leave', $today->copy()->subDays(10), $today->copy()->subDays(9), 2, 'approved');
        $request($other, 2, 'Annual Leave', $today->copy(), $today->copy(), 1, 'approved'); // company 2
    }
}
