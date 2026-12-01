<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

abstract class DomainRecord extends Model
{
    public function setAttribute($key, $value)
    {
        if (in_array($key, ['status', 'custody', 'verification', 'revision'], true)) {
            throw new LogicException('Domain state is changed through a transition service.');
        }

        return parent::setAttribute($key, $value);
    }
}
