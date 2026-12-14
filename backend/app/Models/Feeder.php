<?php

namespace App\Models;

use App\Models\Concerns\HasSequencedId;

use Illuminate\Database\Eloquent\Model;

class Feeder extends Model
{
    use HasSequencedId;

    protected $primaryKey = 'feeder_id';

    /*
     * The primary keys in this database are TEXT, not auto-increment
     * integers: 'USR-001', 'CSC-004', 'SRG-00001'. Eloquent assumes an
     * incrementing integer key unless told otherwise, and casts the key
     * to int when it looks one up -- which turns 'USR-001' into 0 and
     * finds nothing. That is what made every signed-in request come back
     * 401 "Sign in to continue."
     *
     * New keys are allocated from the id_sequences table, never by the
     * database, so incrementing is false as well.
     */
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['origin_csc_id', 'feeder_code', 'feeder_name', 'voltage_level', 'status'];

    public function depot()
    {
        return $this->belongsTo(Depot::class, 'origin_csc_id', 'csc_id');
    }

    public function assets()
    {
        return $this->hasMany(Asset::class, 'feeder_id');
    }

    public function lineSegments()
    {
        return $this->hasMany(LineSegment::class, 'feeder_id');
    }
}
