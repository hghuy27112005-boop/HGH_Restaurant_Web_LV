<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;
use Carbon\Carbon;
use App\Models\Dish;
use App\Models\Rating;
use App\Models\RecommendationExclusion;
use App\Models\User;
use App\Services\DishRankingService;
use App\Services\GeminiChatbotService;
use App\Services\ContentModerationService;
use App\Support\PreferredLanguage;

class RatingController extends Controller
{
    public function __construct(
        private GeminiChatbotService $gemini,
        private ContentModerationService $moderation
    ) {}

    public function byDish(Request $request, $dishId)
    {
        $response = app(\App\Http\Controllers\Admin\Admin_RatingController::class)->byDish($request, $dishId);
        $data = $response->getData(true);
        [$monthStart, $nextMonth] = $this->monthRange(Carbon::now(config('app.timezone')));
        $data['my_review'] = Rating::where('dish_id', $dishId)->where('user_id', Auth::id())
            ->where('created_at', '>=', $monthStart)
            ->where('created_at', '<', $nextMonth)
            ->first(['rating', 'comment', 'created_at']);
        $data['code'] = 'dish_reviews_retrieved';
        return response()->json($data);
    }

    public function eligibleDishes(Request $request)
    {
        $userId = (int) $request->user()->user_id;
        $now = Carbon::now(config('app.timezone'));
        [$monthStart, $nextMonth] = $this->monthRange($now);
        $dishIds = $this->eligibleOrderItems(
            $userId,
            null,
            $monthStart,
            $nextMonth,
            $now
        )->select('order_items.dish_id')->distinct()->pluck('order_items.dish_id');

        $dishes = Dish::where('is_active', true)->orderBy('dish_id')->get();
        $myReviews = Rating::where('user_id', $userId)
            ->whereIn('dish_id', $dishIds)
            ->where('created_at', '>=', $monthStart)
            ->where('created_at', '<', $nextMonth)
            ->get(['dish_id', 'rating', 'comment', 'created_at'])
            ->keyBy('dish_id');

        $eatenDishIds = $dishIds->map(fn ($id) => (int) $id)->all();
        $dishes->each(function (Dish $dish) use ($myReviews, $eatenDishIds) {
            $review = $myReviews->get($dish->dish_id);
            $dish->setAttribute('eaten_this_month', in_array((int) $dish->dish_id, $eatenDishIds, true));
            $dish->setAttribute('my_review', $review ? [
                'rating' => (int) $review->rating,
                'comment' => $review->comment,
                'created_at' => $review->created_at,
            ] : null);
        });

        return response()->json([
            'code' => 'monthly_dishes_listed',
            'data' => $dishes->where('eaten_this_month', true)->values(),
            'not_eaten' => $dishes->where('eaten_this_month', false)->values(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'dish_id' => 'required|exists:dishes,dish_id',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
        ]);

        $dish = Dish::where('is_active', true)->findOrFail($request->dish_id);
        $userId = (int) $request->user()->user_id;
        $language = PreferredLanguage::fromRequest($request);
        $status = $this->moderation->status($userId);
        if ($status['blocked'] ?? false) {
            return response()->json([
                'code' => 'reviews_temporarily_blocked',
                'blocked' => true,
                'message' => $language === 'en' ? 'Reviews are suspended until the end of today.' : 'Bạn đã bị tạm khóa đánh giá trong hôm nay.',
            ], 403);
        }

        $now = Carbon::now(config('app.timezone'));
        [$monthStart, $nextMonth] = $this->monthRange($now);
        if (Rating::where('dish_id', $dish->dish_id)->where('user_id', $userId)
            ->where('created_at', '>=', $monthStart)->where('created_at', '<', $nextMonth)->exists()) {
            return $this->alreadyReviewedResponse($language);
        }
        if (!$this->eligibleOrderItems($userId, (int) $dish->dish_id, $monthStart, $nextMonth, $now)->exists()) {
            return $this->ineligibleDishResponse($language);
        }

        if ($request->filled('comment')) {
            $moderationResult = $this->moderation->check($request->comment, $userId, 'rating', $language);
            if ($moderationResult) {
                return response()->json([
                    'code' => $moderationResult['blocked'] ? 'review_content_blocked' : 'review_content_warning',
                    'success' => false,
                    'blocked' => $moderationResult['blocked'],
                    'warning' => true,
                    'message' => $moderationResult['message'],
                    'moderation' => $moderationResult,
                ], $moderationResult['blocked'] ? 403 : 422);
            }
        }

        $rating = (int) $request->rating;
        $aiResponse = $this->gemini->generateRatingResponse(
            $rating,
            $request->input('comment'),
            $language
        );

        $result = DB::transaction(function () use ($dish, $userId, $rating, $request, $aiResponse) {
            User::where('user_id', $userId)->lockForUpdate()->firstOrFail();
            $now = Carbon::now(config('app.timezone'));
            [$monthStart, $nextMonth] = $this->monthRange($now);

            if (Rating::where('dish_id', $dish->dish_id)->where('user_id', $userId)
                ->where('created_at', '>=', $monthStart)->where('created_at', '<', $nextMonth)->exists()) {
                return ['error' => 'already_reviewed'];
            }

            $eligibleItems = $this->eligibleOrderItems(
                $userId,
                (int) $dish->dish_id,
                $monthStart,
                $nextMonth,
                $now
            );
            if (!$eligibleItems->exists()) {
                return ['error' => 'ineligible'];
            }

            $orderItemId = (clone $eligibleItems)
                ->whereNotExists(function (Builder $query) {
                    $query->selectRaw('1')
                        ->from('reviews')
                        ->whereColumn('reviews.order_item_id', 'order_items.order_item_id');
                })
                ->orderBy('order_items.order_item_id')
                ->value('order_items.order_item_id');

            $review = new Rating();
            $review->forceFill([
                'dish_id' => $dish->dish_id,
                'user_id' => $userId,
                'order_item_id' => $orderItemId,
                'direct_review' => null,
                'rating' => $rating,
                'comment' => $request->input('comment'),
                'ai_response' => $aiResponse,
                'created_at' => $now,
            ]);
            $review->save();

            $exclusion = ['user_id' => $userId, 'dish_id' => $dish->dish_id];
            if ($rating <= 3) {
                RecommendationExclusion::firstOrCreate($exclusion);
            } else {
                RecommendationExclusion::where($exclusion)->delete();
            }

            return ['review' => $review];
        });

        if (($result['error'] ?? null) === 'already_reviewed') {
            return $this->alreadyReviewedResponse($language);
        }
        if (($result['error'] ?? null) === 'ineligible') {
            return $this->ineligibleDishResponse($language);
        }

        // The existing queue worker recomputes the ranking after the review commits.
        try {
            dispatch(static function () {
                app(DishRankingService::class)->recompute();
            });
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'code' => 'review_created',
            'success' => true,
            'message' => $language === 'en' ? 'Your review has been saved.' : 'Đã lưu đánh giá của bạn!',
            'data' => $result['review'],
        ]);
    }

    private function monthRange(Carbon $now): array
    {
        $monthStart = $now->copy()->startOfMonth();
        return [$monthStart, $monthStart->copy()->addMonth()];
    }

    private function eligibleOrderItems(
        int $userId,
        ?int $dishId,
        Carbon $monthStart,
        Carbon $nextMonth,
        Carbon $now
    ): Builder {
        $query = DB::table('order_items')
            ->join('orders', 'orders.order_id', '=', 'order_items.order_id')
            ->where('orders.user_id', $userId);

        if ($dishId !== null) {
            $query->where('order_items.dish_id', $dishId);
        }

        return $query->where(function (Builder $orders) use ($monthStart, $nextMonth, $now) {
            $orders->where(function (Builder $deliveryOrder) use ($monthStart, $nextMonth, $now) {
                $deliveryOrder->where('orders.order_type', 'delivery')
                    ->whereExists(function (Builder $delivery) use ($monthStart, $nextMonth, $now) {
                        $delivery->selectRaw('1')
                            ->from('deliveries')
                            ->whereColumn('deliveries.order_id', 'orders.order_id')
                            ->where('deliveries.delivery_status', 'completed')
                            ->whereNotNull('deliveries.delivered_at')
                            ->where('deliveries.delivered_at', '>=', $monthStart)
                            ->where('deliveries.delivered_at', '<', $nextMonth)
                            ->where('deliveries.delivered_at', '<=', $now);
                    });
            })->orWhere(function (Builder $bookingOrder) use ($monthStart, $nextMonth, $now) {
                $bookingOrder->where('orders.order_type', 'booking_table')
                    ->whereExists(function (Builder $booking) use ($monthStart, $nextMonth, $now) {
                        $booking->selectRaw('1')
                            ->from('booking_tables')
                            ->whereColumn('booking_tables.order_id', 'orders.order_id')
                            ->whereIn('booking_tables.booking_status', \App\Models\BookingTable::persistedStatuses(['scheduled', 'preparing', 'completed']))
                            ->where('booking_tables.B_payment_status', 'paid')
                            ->whereRaw('(booking_tables.booking_date + booking_tables.start_time) >= ?', [$monthStart->format('Y-m-d H:i:s')])
                            ->whereRaw('(booking_tables.booking_date + booking_tables.start_time) < ?', [$nextMonth->format('Y-m-d H:i:s')])
                            ->whereRaw('(booking_tables.booking_date + booking_tables.start_time) <= ?', [$now->format('Y-m-d H:i:s')]);
                    });
            });
        });
    }

    private function alreadyReviewedResponse(string $language)
    {
        return response()->json([
            'code' => 'review_already_submitted_this_month',
            'message' => $language === 'en'
                ? 'You have already reviewed this dish this month. Please wait until next month.'
                : 'Bạn đã đánh giá món này tháng này rồi. Vui lòng đợi đến tháng sau',
        ], 409);
    }

    private function ineligibleDishResponse(string $language)
    {
        return response()->json([
            'code' => 'dish_not_eligible_for_review',
            'message' => $language === 'en'
                ? 'You can review a dish only after a completed order containing it this month.'
                : 'Bạn chỉ có thể đánh giá món đã mua trong đơn hoàn tất của tháng này.',
        ], 403);
    }
}
