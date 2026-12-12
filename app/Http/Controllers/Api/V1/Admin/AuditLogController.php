<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminAuditLogIndexRequest;
use App\Http\Resources\Admin\AuditLogResource;
use App\Models\AuditLog;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AuditLogController extends Controller
{
    // GET /api/v1/admin/audit-logs  (needs audit.view). Read-only: entries can never be changed.
    public function index(AdminAuditLogIndexRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $query = AuditLog::query()->with('user:id,name,email');

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $like = '%'.addcslashes($search, '%_\\').'%'; // % and _ typed by the user are plain text, not wildcards
            $query->where(function ($q) use ($like) {
                $q->where('description', 'like', $like)
                    ->orWhere('action', 'like', $like);
            });
        }

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        if (! empty($filters['area'])) {
            $query->where(function ($inArea) use ($filters) {
                foreach (AuditLog::AREAS[$filters['area']] as $prefix) {
                    $inArea->orWhere('action', 'like', $prefix.'%');
                }
            });
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        $logs = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        return AuditLogResource::collection($logs);
    }
}
