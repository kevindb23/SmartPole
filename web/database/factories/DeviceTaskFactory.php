<?php

namespace Database\Factories;

use App\Models\DeviceTask;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class DeviceTaskFactory extends Factory
{
    protected $model = DeviceTask::class;

    public function definition(): array
    {
        return [
            'device_id' => DeviceFactory::new(),
            'action' => 'play',
            'status' => 'queued',
        ];
    }
}
