<?php

namespace Database\Factories;

use App\Models\DeviceCommand;
use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class DeviceCommandFactory extends Factory
{
    protected $model = DeviceCommand::class;

    public function definition(): array
    {
        return [
            'device_id' => DeviceFactory::new(),
            'type' => 'restart',
            'status' => 'new',
        ];
    }
}
