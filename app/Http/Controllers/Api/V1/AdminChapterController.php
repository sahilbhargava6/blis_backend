<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\ChapterMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AdminChapterController extends Controller
{
    /**
     * All chapters with seat counts, plus totals for the dashboard.
     */
    public function index()
    {
        $chapters = Chapter::withCount('members')
            ->orderBy('city')
            ->orderBy('name')
            ->get();

        $totalMembers = $chapters->sum('members_count');

        return response()->json([
            'chapters' => $chapters->map(fn (Chapter $chapter) => $chapter->toPublicArray()),
            'totals' => [
                'chapters' => $chapters->count(),
                'members' => $totalMembers,
                'full_chapters' => $chapters->where('members_count', '>=', Chapter::CAPACITY)->count(),
                'seats_left' => $chapters->count() * Chapter::CAPACITY - $totalMembers,
            ],
        ]);
    }

    /**
     * Create a new chapter.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('chapters')->where(fn ($query) => $query->where('city', $request->input('city'))),
            ],
            'city' => 'required|string|max:80',
            'area' => 'nullable|string|max:120',
            'meets' => 'nullable|string|max:120',
            'latitude' => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
        ], [
            'name.unique' => 'A chapter with this name already exists in this city.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $chapter = Chapter::create($validator->validated());
        $chapter->members_count = 0;

        return response()->json([
            'message' => 'Chapter created successfully.',
            'chapter' => $chapter->toPublicArray(),
        ], 201);
    }

    /**
     * Everyone who has joined a chapter, newest first.
     */
    public function members($id)
    {
        $chapter = Chapter::withCount('members')->findOrFail($id);

        return response()->json([
            'chapter' => $chapter->toPublicArray(),
            'members' => $chapter->members()->latest()->get(),
        ]);
    }

    /**
     * The latest joins across all chapters.
     */
    public function recentMembers()
    {
        $members = ChapterMember::with('chapter:id,name,city')
            ->latest()
            ->limit(20)
            ->get();

        return response()->json(['members' => $members]);
    }

    /**
     * Remove someone from a chapter, freeing their seat.
     */
    public function destroyMember($chapterId, $memberId)
    {
        $member = ChapterMember::where('chapter_id', $chapterId)->findOrFail($memberId);
        $member->delete();

        return response()->json(['message' => 'Member removed from the chapter.']);
    }
}
