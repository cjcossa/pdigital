<?php

namespace App\Http\Controllers;

use App\DTO\UserData;
use App\Helpers\ApiResponse;
use App\Interfaces\GroupRepositoryInterface;
use App\Interfaces\UserRepositoryInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;


class UserController extends Controller 
{
    private UserRepositoryInterface $_userRepository;
    private GroupRepositoryInterface $_groupRepository;

    public function __construct(
        UserRepositoryInterface $userRepository,
        GroupRepositoryInterface $groupRepository
    )
    {
        $this->_userRepository = $userRepository;
        $this->_groupRepository = $groupRepository;
    }

    public function index(): JsonResponse 
    {
        return response()->json([
            'data' => $this->_userRepository->getAllUsers()
        ]);
    }

    public function store(Request $request): JsonResponse 
    {
        abort_unless($this->_groupRepository->isSystemAdmin($request->user()), 403);

        $userDetails = $request->only([
            'username',
            'name',
            'phone_number',
            'group',
            'password'
        ]);

        return response()->json(
            [
                'data' => $this->_userRepository->createUser($userDetails)
            ],
            Response::HTTP_CREATED
        );
    }

    public function show(Request $request): JsonResponse 
    {
        $userId = $request->route('id');

        return response()->json([
            'data' => $this->_userRepository->getUserById($userId)
        ]);
    }

    public function update(Request $request): JsonResponse 
    {
        abort_unless($this->_groupRepository->isSystemAdmin($request->user()), 403);

        $userId = $request->route('id');
        // O dashboard envia "name" e "phone_number"; a tabela usa first_name/last_name/primary_phone.
        $validated = $request->validate([
            'name' => 'sometimes|string|max:200',
            'first_name' => 'sometimes|string|max:100',
            'last_name' => 'sometimes|string|max:100',
            'phone_number' => 'sometimes|string|unique:users,primary_phone,' . $userId . ',id',
            'pin' => 'sometimes|string|min:4',
        ]);

        $userDetails = array_intersect_key($validated, array_flip(['first_name', 'last_name']));
        if (isset($validated['name'])) {
            $parts = preg_split('/\s+/', trim($validated['name']), 2);
            $userDetails['first_name'] = $parts[0];
            $userDetails['last_name'] = $parts[1] ?? '';
        }
        if (isset($validated['phone_number'])) {
            $userDetails['primary_phone'] = $validated['phone_number'];
        }
        if (isset($validated['pin'])) {
            $userDetails['pin'] = Hash::make($validated['pin']);
        }

        return response()->json([
            'data' => $this->_userRepository->updateUser($userId, $userDetails)
        ]);
    }

    public function destroy(Request $request): JsonResponse 
    {
        abort_unless($this->_groupRepository->isSystemAdmin($request->user()), 403);

        $userId = $request->route('id');
        $this->_userRepository->deleteUser($userId);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    public function user(Request $request): JsonResponse
    {
        $group = $request->input('group');
        
        return response()->json([
            'data' => $this->_userRepository->getUsersByGroup($group)
        ]);
    }

    public function saving(): JsonResponse
    {   
        return response()->json([
            'data' => $this->_userRepository->getUsersToSaving()
        ]);
    }

    public function authenticate(Request $request): JsonResponse
    {   
        try
        {
            $validated = $request->validate([
                'pin' => 'required|string',
                'primaryphone' => 'required|string'
            ]);
        
            parent::setResponse($this->_userRepository->loginUser(UserData::fromArray($validated)));

            $status = match (true) {
                parent::getResponse()->success => 201,
                parent::getResponse()->message === __('auth.failed') => 401,
                default => 500,
            };

            return ApiResponse::send(
                success: parent::getResponse()->success,
                message: parent::getResponse()->message,
                status: $status,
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

    public function logout(Request $request): JsonResponse
    {   
        return response()->json([
            'data' => $this->_userRepository->logoutUser($request)
        ]);
    }
}
