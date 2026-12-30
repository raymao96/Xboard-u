<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Models\TicketHiddenUser;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\TicketAttachmentService;
use App\Services\TicketService;
use App\Support\AdminListQuery;
use App\Support\ClientIp;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function fetch(Request $request)
    {
        if ($request->input('id')) {
            return $this->fetchTicketById($request);
        } else {
            return $this->fetchTickets($request);
        }
    }

    private function formatMessagesWithAttachments($messages): array
    {
        return $messages->map(function ($msg) {
            $data = $msg->toArray();
            $data['attachments'] = $msg->relationLoaded('attachments')
                ? $msg->attachments
                    ->map(fn ($attachment) => $attachment->toAttachmentPayload())
                    ->values()
                    ->all()
                : [];
            return $data;
        })->values()->all();
    }

    /**
     * Summary of fetchTicketById
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    private function fetchTicketById(Request $request)
    {
        $ticket = Ticket::with(['messages.attachments', 'user'])->withExists('hiddenUser as is_hidden')->find($request->input('id'));

        if (!$ticket) {
            return $this->fail([400202, '工单不存在']);
        }
        $ticket->messages->each(fn($msg) => $msg->setRelation('ticket', $ticket));
        $result = $ticket->toArray();
        $result['messages'] = $this->formatMessagesWithAttachments($ticket->messages);
        $result['user'] = UserController::transformUserData($ticket->user);
        $locale = ClientIp::resolveLocaleFromRequest($request);
        if (!empty($ticket->client_ip)) {
            $result['latest_login'] = [
                'ip' => $ticket->client_ip,
                'ip_subnet' => $ticket->client_ip_subnet,
                'ip_location' => ClientIp::resolveLocationForLocale($ticket->client_ip, $locale, $ticket->client_ip_location),
                'device_summary' => $ticket->client_device_summary,
                'created_at' => $ticket->client_ip_recorded_at ?? $ticket->updated_at ?? $ticket->created_at,
            ];
        } else {
            $latestLogin = UserLoginLog::query()
                ->select(['ip', 'ip_subnet', 'ip_location', 'device_summary', 'created_at'])
                ->where('user_id', $ticket->user_id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
            $result['latest_login'] = $latestLogin
                ? [
                    'ip' => $latestLogin->ip,
                    'ip_subnet' => $latestLogin->ip_subnet,
                    'ip_location' => ClientIp::resolveLocationForLocale($latestLogin->ip, $locale, $latestLogin->ip_location),
                    'device_summary' => $latestLogin->device_summary,
                    'created_at' => $latestLogin->created_at,
                ]
                : null;
        }

        return $this->success($result);
    }

    /**
     * Summary of fetchTickets
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response
     */
    private function fetchTickets(Request $request)
    {
        $request->validate(['visibility' => 'sometimes|in:normal,hidden,all']);
        $ticketModel = Ticket::with('user')
            ->withExists('hiddenUser as is_hidden')
            ->adminVisibility($request->input('visibility', 'normal'))
            ->when($request->has('status'), function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->when($request->has('reply_status'), function ($query) use ($request) {
                $query->whereIn('reply_status', $request->input('reply_status'));
            })
            ->when($request->filled('email'), function ($query) use ($request) {
                $query->whereHas('user', function ($q) use ($request) {
                    $q->where('email', User::normalizeEmail($request->input('email')));
                });
            });

        AdminListQuery::applySimple($request, $ticketModel,
            'id user_id subject level reply_status status created_at updated_at');
        $tickets = $ticketModel
            ->latest('updated_at')
            ->paginate(
                perPage: $request->integer('pageSize', 10),
                page: $request->integer('current', 1)
            );

        // 获取items然后映射转换
        $items = collect($tickets->items())->map(function ($ticket) {
            $ticketData = $ticket->toArray();
            $ticketData['user'] = UserController::transformUserData($ticket->user);
            return $ticketData;
        })->all();

        return response([
            'data' => $items,
            'total' => $tickets->total()
        ]);
    }

    public function visibility(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|exists:v2_user,id',
            'hidden' => 'required|boolean',
        ]);

        if ($data['hidden']) {
            TicketHiddenUser::firstOrCreate(['user_id' => $data['user_id']]);
        } else {
            TicketHiddenUser::where('user_id', $data['user_id'])->delete();
        }

        return $this->success(true);
    }

    public function reply(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric',
            'message' => 'nullable|string'
        ], [
            'id.required' => '工单ID不能为空',
        ]);
        $rawMessage = $request->input('message');
        $message = is_string($rawMessage) ? $rawMessage : '';
        $attachments = app(TicketAttachmentService::class)->extractFiles($request);
        if (trim($message) === '' && empty($attachments)) {
            return $this->fail([422, '消息或图片不能同时为空']);
        }
        $ticketService = new TicketService();
        $ticketService->replyByAdmin(
            $request->input('id'),
            $message,
            $request->user()->id,
            $attachments
        );
        return $this->success(true);
    }

    public function close(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '工单ID不能为空'
        ]);
        try {
            $ticket = Ticket::findOrFail($request->input('id'));
            $ticket->status = Ticket::STATUS_CLOSED;
            $ticket->save();
            return $this->success(true);
        } catch (ModelNotFoundException $e) {
            return $this->fail([400202, '工单不存在']);
        } catch (\Exception $e) {
            return $this->fail([500101, '关闭失败']);
        }
    }

    public function open(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '工单ID不能为空'
        ]);
        $ticketService = new TicketService();
        $ticketService->openByAdmin($request->input('id'));
        return $this->success(true);
    }

    public function show($ticketId)
    {
        $ticket = Ticket::with([
            'user',
            'messages' => function ($query) {
                $query->with(['attachments']);
            }
        ])->findOrFail($ticketId);

        $ticket->messages->each(fn($msg) => $msg->setRelation('ticket', $ticket));
        $result = $ticket->toArray();
        $result['messages'] = $this->formatMessagesWithAttachments($ticket->messages);

        return response()->json([
            'data' => $result
        ]);
    }
}
