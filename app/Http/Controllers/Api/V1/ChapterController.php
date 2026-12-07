<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\ChapterMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ChapterController extends Controller
{
    /**
     * List every chapter with its seat counts, for the public join form.
     */
    public function index()
    {
        $chapters = Chapter::withCount('members')
            ->orderBy('city')
            ->orderBy('name')
            ->get()
            ->map(fn (Chapter $chapter) => $chapter->toPublicArray());

        return response()->json(['chapters' => $chapters]);
    }

    /**
     * Join a chapter. Refused once the chapter has reached its capacity.
     */
    public function join(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|min:2|max:120',
            'phone' => ['required', 'string', 'max:32', 'regex:/^\+?[\d\s\-()]{7,}$/'],
            'age' => 'required|integer|min:18|max:100',
            'business_name' => 'required|string|max:160',
            'business_type' => 'required|string|max:80',
        ], [
            'age.min' => 'You need to be 18 or older to join.',
            'phone.regex' => 'Please enter a valid phone number.',
        ]);

        $phone = ChapterMember::normalizePhone((string) $request->input('phone', ''));
        $digits = strlen(ltrim($phone, '+'));
        $validator->after(function ($validator) use ($digits) {
            if (! $validator->errors()->has('phone') && ($digits < 7 || $digits > 15)) {
                $validator->errors()->add('phone', 'Please enter a valid phone number.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Lock the chapter row so two people can't both take the last seat.
        return DB::transaction(function () use ($request, $id, $phone) {
            $chapter = Chapter::lockForUpdate()->findOrFail($id);

            if ($chapter->members()->where('phone', $phone)->exists()) {
                return response()->json([
                    'errors' => ['phone' => ['This phone number has already joined this chapter.']],
                ], 422);
            }

            if ($chapter->members()->count() >= Chapter::CAPACITY) {
                return response()->json([
                    'message' => 'Sorry, this chapter is full. Please pick another one.',
                    'chapter' => $chapter->toPublicArray(),
                ], 409);
            }

            $chapter->members()->create([
                'name' => trim($request->input('name')),
                'phone' => $phone,
                'age' => (int) $request->input('age'),
                'business_name' => trim($request->input('business_name')),
                'business_type' => $request->input('business_type'),
            ]);

            return response()->json([
                'message' => 'You have joined the chapter.',
                'chapter' => $chapter->toPublicArray(),
            ], 201);
        });
    }
}
