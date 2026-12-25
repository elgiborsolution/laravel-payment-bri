<?php

namespace ESolution\BriPayments\Models;

use Illuminate\Database\Eloquent\Model;

abstract class BriBaseModel extends Model
{
    /**
     * Connection from config('bri.connection'); null = the app's current default connection.
     * (env() is not used: it returns null once config is cached and ignores runtime switches.)
     */
    public function getConnectionName()
    {
        return config('bri.connection') ?? parent::getConnectionName();
    }
}
