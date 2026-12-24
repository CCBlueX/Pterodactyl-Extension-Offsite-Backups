<?php

declare(strict_types=1);

namespace OffsiteBackups\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OffsiteBackups\Http\Presenters\ArchivePresenter;
use OffsiteBackups\Models\Archive;
use OffsiteBackups\Services\Archives;
use OffsiteBackups\Services\OfflineServers;
use Pterodactyl\Models\Server;

final class ArchiveController
{
    private const int PER_PAGE = 25;

    public function __construct(private readonly Archives $archives) {}

    public function index(Request $request): JsonResponse
    {
        $page = max(1, $request->integer('page', 1));
        $query = Archive::query()->with(ArchivePresenter::WITH)->latest('id');

        return new JsonResponse([
            'available' => Archives::destination() !== null,
            'data' => $query->clone()->forPage($page, self::PER_PAGE)->get()->map(ArchivePresenter::forAdmin(...))->all(),
            'meta' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $query->count()],
        ]);
    }

    public function candidates(Request $request, OfflineServers $servers): JsonResponse
    {
        return new JsonResponse($servers->page($request->integer('page', 1)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['server_id' => ['required', 'integer']]);
        $archive = $this->archives->archive(Server::query()->findOrFail((int) $data['server_id']), $request->user());
        $this->archives->startNow($archive);

        return new JsonResponse(ArchivePresenter::forAdmin($archive->refresh()->load(ArchivePresenter::WITH)), 202);
    }

    public function recover(Request $request, int $id): Response
    {
        $archive = Archive::query()->findOrFail($id);
        $this->archives->recover($archive, $request->user());
        $this->archives->startNow($archive);

        return response()->noContent();
    }

    public function cancel(int $id): Response
    {
        $this->archives->cancel(Archive::query()->findOrFail($id));

        return response()->noContent();
    }

    public function destroy(int $id): Response
    {
        $this->archives->delete(Archive::query()->with('copy.destination')->findOrFail($id));

        return response()->noContent();
    }
}
