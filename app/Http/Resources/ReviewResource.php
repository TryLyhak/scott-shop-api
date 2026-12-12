<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rating' => (int) $this->rating,
            'title' => $this->title,
            'comment' => $this->comment,
            'status' => $this->status,
            'reviewer' => $this->reviewerName(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * The name shown with a public review: the first name and the first letter of the
     * last name, so the full name stays private.
     *
     * "Dara Sok" -> "Dara S."   "  Dara   Sok  " -> "Dara S."   "Dara" -> "Dara"
     * "សុខ ដារ៉ា" -> "សុខ ដ."   "QA Tester One (edited)" -> "QA O."   "" -> "Customer" (translated)
     */
    private function reviewerName(): string
    {
        $name = (string) $this->user?->name;

        // Any kind of space counts as a space, also the zero-width space that Khmer
        // keyboards often put between words. Other invisible characters are removed.
        $name = preg_replace('/[\s\p{Z}\x{200B}]+/u', ' ', $name) ?? '';
        $name = preg_replace('/\p{Cf}/u', '', $name) ?? '';

        // Only words with a letter or a digit ("-" or "()" alone is not a name)
        $words = array_values(array_filter(
            explode(' ', $name),
            fn (string $word): bool => preg_match('/[\p{L}\p{N}]/u', $word) === 1,
        ));

        if ($words === []) {
            return __('shop.review.anonymous');
        }

        // The initial comes from the last word that starts with a letter,
        // so "(edited)" or "2" at the end is skipped
        foreach (array_reverse(array_slice($words, 1)) as $word) {
            if (preg_match('/^\p{L}/u', $word, $letter) === 1) {
                return $words[0].' '.mb_strtoupper($letter[0]).'.';
            }
        }

        return $words[0];
    }
}
