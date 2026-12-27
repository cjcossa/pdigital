<?php

namespace App\Http\Controllers;

use App\Interfaces\UserJoinRequestRepositoryInterface;
use App\Enums\Status;
use App\Models\Group;
use App\Models\GroupCycle;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\DTO\UserJoinData;
use App\Helpers\ApiResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserJoinRequestController extends Controller 
{
    private UserJoinRequestRepositoryInterface $_userJoinRequestRepository;

    public function __construct(UserJoinRequestRepositoryInterface $userJoinRequestRepository) 
    {
        $this->_userJoinRequestRepository = $userJoinRequestRepository;
    }

    public function store(Request $request) 
    {
        try
        {
            // O membro conhece apenas o codigo de adesao (jcod), nao o UUID do grupo.
            if (! $request->filled('gid') && $request->filled('jcod')) {
                $groupId = Group::query()
                    ->where('join_code', strtoupper(trim((string) $request->input('jcod'))))
                    ->value('id');

                if ($groupId === null) {
                    return ApiResponse::send(
                        success: false,
                        message: 'Código de grupo inválido.',
                        status: 422,
                        errors: ['jcod' => ['Código de grupo inválido.']]
                    );
                }

                $request->merge(['gid' => $groupId]);
            }

            $validated = $request->validate([
                'gid' => 'required|uuid|exists:groups,id',
                'gcid' => [
                    'nullable',
                    'uuid',
                    Rule::exists('group_cycles', 'id')
                        ->where('group_id', $request->input('gid')),
                ],
            ]);

            $userId = $request->user()->id;
            $groupId = $validated['gid'];

            if (DB::table('group_users')->where('user_id', $userId)->where('group_id', $groupId)->exists()) {
                return $this->rejectJoin('Já pertence a este grupo.');
            }

            $hasOpenRequest = DB::table('user_join_requests')
                ->where('user_id', $userId)
                ->where('group_id', $groupId)
                ->whereIn('status', [Status::PENDING->value, Status::APPROVED->value])
                ->exists();
            if ($hasOpenRequest) {
                return $this->rejectJoin('Já existe um pedido de adesão pendente para este grupo.');
            }

            // group_users exige um ciclo: sem ciclo indicado, usa o ciclo activo mais recente.
            $cycleId = $validated['gcid'] ?? GroupCycle::query()
                ->where('group_id', $groupId)
                ->where('status', Status::ACTIVE->value)
                ->orderByDesc('start_date')
                ->orderByDesc('created_at')
                ->value('id');
            if ($cycleId === null) {
                return $this->rejectJoin('Este grupo ainda não tem um ciclo activo. Contacte o gestor do grupo.');
            }

            $validated = [
                'rid' => Role::query()->where('name', 'member')->firstOrFail()->id,
                'tid' => $userId,
                'gid' => $groupId,
                'uid' => $userId,
                'gcid' => $cycleId,
            ];
        
            parent::setResponse(
                $this->_userJoinRequestRepository->createUserJoin(
                    UserJoinData::fromArray($validated)
                    )
            );

            return ApiResponse::send(
                success: parent::getResponse()->success, 
                message: parent::getResponse()->message, 
                status: parent::getResponse()->success ? 201 : 500, 
                data: parent::getResponse()->data
            );

        }
        catch(ValidationException $e)
        {
            return ApiResponse::send(
                success: false,
                message: 'Mensagem de erro',
                status: 422, 
                errors: $e->errors()
            );
        }
    }
    private function rejectJoin(string $message)
    {
        return ApiResponse::send(
            success: false,
            message: $message,
            status: 422,
            errors: ['jcod' => [$message]]
        );
    }

    public function update(Request $request)
    {
        parent::setResponse($this->_userJoinRequestRepository->updateUserJoin(UserJoinData::fromArray($request->all())));

        return ApiResponse::send(
            success: parent::getResponse()->success, 
            message: parent::getResponse()->message, 
            status: parent::getResponse()->success ? 200 : 500, 
            data: parent::getResponse()->data
        );
    }
}
