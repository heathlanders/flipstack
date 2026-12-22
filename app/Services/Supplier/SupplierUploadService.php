<?php

namespace App\Services\Supplier;

use App\Models\Catalog\ProductIntakeQueue;
use App\Models\Organization\Team;
use App\Models\Supplier\SupplierProductSubmission;
use App\Models\User\User;
use Illuminate\Support\Facades\DB;

class SupplierUploadService
{
    /**
     * Create a new supplier product submission.
     */
    public function submit(array $data, string $supplierId, string $orgId): SupplierProductSubmission
    {
        return SupplierProductSubmission::create([
            'organization_id' => $orgId,
            'supplier_id' => $supplierId,
            'status' => SupplierProductSubmission::STATUS_PENDING_REVIEW,
            'submitted_data' => $data,
        ]);
    }

    /**
     * Approve a submission and create a ProductIntakeQueue item.
     *
     * Returns false when the submission is no longer pending review (decided under a row lock,
     * so concurrent or repeated reviews cannot create a second intake row).
     *
     * @throws \DomainException when the organization has no team to own the intake item
     */
    public function approve(SupplierProductSubmission $submission, User|int $reviewer): bool
    {
        $reviewer = $reviewer instanceof User ? $reviewer : User::findOrFail($reviewer);
        $reviewerId = $reviewer->id;

        return DB::transaction(function () use ($submission, $reviewer, $reviewerId) {
            $locked = SupplierProductSubmission::withoutGlobalScopes()->lockForUpdate()->find($submission->id);
            if (! $locked || $locked->status !== SupplierProductSubmission::STATUS_PENDING_REVIEW) {
                return false;
            }

            $data = $locked->submitted_data;
            // product_intake_queue.team_id / captured_by are NOT NULL: the reviewer's team in this org
            $teamId = Team::where('organization_id', $locked->organization_id)
                ->where('id', $reviewer->current_team_id)->value('id')
                ?? Team::where('organization_id', $locked->organization_id)->orderBy('id')->value('id');

            if (! $teamId) {
                throw new \DomainException('This organization has no team yet. Create a team before approving submissions.');
            }

            $intakeItem = ProductIntakeQueue::create([
                'organization_id' => $locked->organization_id,
                'team_id' => $teamId,
                'captured_by' => $reviewerId,
                'supplier_id' => $locked->supplier_id,
                'barcode' => $data['barcode'] ?? null,
                'user_notes' => $data['description'] ?? null,
                'photos' => $data['images'] ?? [],
                'processing_status' => 'pending',
                'capture_method' => 'supplier_upload',
                'captured_at' => now(),
            ]);

            $locked->update([
                'status' => SupplierProductSubmission::STATUS_APPROVED,
                'intake_queue_id' => $intakeItem->id,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
            ]);
            $submission->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Reject a submission with review notes. Returns false when it is no longer pending review.
     */
    public function reject(SupplierProductSubmission $submission, int $reviewerId, string $notes): bool
    {
        return DB::transaction(function () use ($submission, $reviewerId, $notes) {
            $locked = SupplierProductSubmission::withoutGlobalScopes()->lockForUpdate()->find($submission->id);
            if (! $locked || $locked->status !== SupplierProductSubmission::STATUS_PENDING_REVIEW) {
                return false;
            }

            $locked->update([
                'status' => SupplierProductSubmission::STATUS_REJECTED,
                'review_notes' => $notes,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
            ]);
            $submission->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Get submission statistics for an organization.
     */
    public function getSubmissionStats(string $orgId): array
    {
        $counts = SupplierProductSubmission::where('organization_id', $orgId)
            ->selectRaw("COUNT(CASE WHEN status = 'pending_review' THEN 1 END) as pending")
            ->selectRaw("COUNT(CASE WHEN status = 'approved' THEN 1 END) as approved")
            ->selectRaw("COUNT(CASE WHEN status = 'rejected' THEN 1 END) as rejected")
            ->first();

        return [
            'pending' => (int) $counts->pending,
            'approved' => (int) $counts->approved,
            'rejected' => (int) $counts->rejected,
        ];
    }
}
