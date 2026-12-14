<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class UserDataScope
{
    public static function isAdmin(User $user): bool
    {
        return $user->role?->role_code === 'ADMIN';
    }

    public static function areaId(User $user): ?string
    {
        return $user->area_id ? (string) $user->area_id : null;
    }

    public static function serviceCentreId(User $user): ?string
    {
        $id = $user->service_centre_id ?: $user->csc_id;

        return $id ? (string) $id : null;
    }

    public static function allowsArea(User $user, string|int|null $areaId): bool
    {
        if (self::isAdmin($user) || $user->scope_level === 'province') {
            return true;
        }

        if (! $areaId) {
            return false;
        }

        if ($user->scope_level === 'area' || $user->scope_level === 'own_records') {
            return self::areaId($user) !== null
                && self::areaId($user) === (string) $areaId;
        }

        if ($user->scope_level === 'service_centre') {
            $assignedArea = self::areaIdForCsc(self::serviceCentreId($user));
            return $assignedArea !== null && $assignedArea === (string) $areaId;
        }

        return false;
    }

    public static function allowsServiceCentre(User $user, string|int|null $cscId): bool
    {
        if (self::isAdmin($user) || $user->scope_level === 'province') {
            return true;
        }

        if (! $cscId) {
            return false;
        }

        if ($user->scope_level === 'service_centre') {
            return self::serviceCentreId($user) === (string) $cscId;
        }

        $areaId = self::areaIdForCsc((string) $cscId);

        return $areaId !== null && self::allowsArea($user, $areaId);
    }

    public static function allowsProvince(User $user, string|int|null $provinceId): bool
    {
        if (self::isAdmin($user) || $user->scope_level === 'province') {
            return true;
        }

        if (! $provinceId) {
            return false;
        }

        $areaId = self::areaId($user);
        if ($user->scope_level === 'service_centre') {
            $areaId = self::areaIdForCsc(self::serviceCentreId($user));
        }

        return $areaId !== null
            && (string) DB::table('areas')->where('area_id', $areaId)->value('province_id') === (string) $provinceId;
    }

    public static function constrainPlace(
        Builder $query,
        User $user,
        string $areaColumn = 'area_id',
        string $cscColumn = 'csc_id'
    ): Builder
    {
        if (self::isAdmin($user) || $user->scope_level === 'province') {
            return $query;
        }

        if ($user->scope_level === 'service_centre') {
            $cscId = self::serviceCentreId($user);
            return $cscId ? $query->where($cscColumn, $cscId) : $query->whereRaw('1 = 0');
        }

        if ($user->scope_level === 'own_records') {
            return $query->whereRaw('1 = 0');
        }

        $areaId = self::areaId($user);

        return $areaId ? $query->where($areaColumn, $areaId) : $query->whereRaw('1 = 0');
    }

    public static function constrainCsc(Builder $query, User $user, string $cscColumn = 'csc_id'): Builder
    {
        if (self::isAdmin($user) || $user->scope_level === 'province') {
            return $query;
        }

        if ($user->scope_level === 'service_centre') {
            $cscId = self::serviceCentreId($user);
            return $cscId ? $query->where($cscColumn, $cscId) : $query->whereRaw('1 = 0');
        }

        if ($user->scope_level === 'own_records') {
            return $query->whereRaw('1 = 0');
        }

        $areaId = self::areaId($user);
        if (! $areaId) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($cscColumn, DB::table('csc_depots')
            ->select('csc_id')
            ->where('area_id', $areaId));
    }

    private static function areaIdForCsc(?string $cscId): ?string
    {
        if (! $cscId) {
            return null;
        }

        $areaId = DB::table('csc_depots')->where('csc_id', $cscId)->value('area_id');

        return $areaId === null ? null : (string) $areaId;
    }
}
