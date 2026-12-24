<?php

declare(strict_types=1);

namespace OffsiteBackups\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OffsiteBackups\Http\Presenters\ArchivePresenter;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Services\Archives;
use Pterodactyl\Models\Server;

final class ClientArchiveController
{
    public function __construct(private readonly Archives $archives) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $archives = Archive::query()->with(ArchivePresenter::WITH)->whereNotNull('server_id')
            ->when(! $user->root_admin, static fn (Builder $query) => $query->whereHas('server', static fn (Builder $server) => $server
                ->where('owner_id', $user->id)
                ->orWhereHas('subusers', static fn (Builder $subuser) => $subuser->where('user_id', $user->id))))
            ->orderBy('id')
            ->get()
            ->keyBy('server_id');

        return new JsonResponse(['data' => $archives->map(static fn (Archive $archive): array => ArchivePresenter::forUser($archive, $user))->values()->all()]);
    }

    public function store(Request $request, string $uuid): JsonResponse
    {
        $archive = $this->archives->archive($this->server($request, $uuid), $request->user());
        $this->archives->startNow($archive);

        return new JsonResponse(ArchivePresenter::forUser($archive->refresh()->load(ArchivePresenter::WITH), $request->user()), 202);
    }

    public function recover(Request $request, string $uuid): Response
    {
        $archive = $this->archive($request, $uuid);
        $this->archives->recover($archive, $request->user());
        $this->archives->startNow($archive);

        return response()->noContent();
    }

    public function destroy(Request $request, string $uuid): Response
    {
        $this->archives->cancel($this->archive($request, $uuid));

        return response()->noContent();
    }

    private function archive(Request $request, string $uuid): Archive
    {
        return Archive::query()->where('server_id', $this->server($request, $uuid)->id)->latest('id')->firstOrFail();
    }

    private function server(Request $request, string $uuid): Server
    {
        $user = $request->user();

        return Server::query()->where('uuid', $uuid)->when(! $user->root_admin, static fn (Builder $query) => $query->where('owner_id', $user->id))->firstOrFail();
    }
}
