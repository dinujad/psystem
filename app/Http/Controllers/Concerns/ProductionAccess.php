<?php

namespace App\Http\Controllers\Concerns;

use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionStageEmployee;

/** Who may do what in production. */
trait ProductionAccess
{
    private function checkAccess()
    {
        if ($this->hasFullProductionAccess() || ProductionStageEmployee::where('user_id', auth()->id())->exists()) {
            return;
        }

        abort(403, 'Unauthorized.');
    }

    private function isProductionManager(): bool
    {
        return auth()->user()->can('production.manager');
    }

    private function checkManagerAccess()
    {
        if (! $this->isProductionManager()) {
            abort(403, 'Production Manager access required.');
        }
    }

    private function checkTeamAdmin()
    {
        $businessId = session('business.id');
        if (! auth()->user()->hasRole('Admin#'.$businessId) && ! $this->isAdmin()) {
            abort(403, 'Only admin can manage production teams.');
        }
    }

    private function isMonitor(): bool
    {
        return $this->isAdmin() || $this->isProductionManager();
    }

    private function checkMonitor(): void
    {
        if (! $this->isMonitor()) {
            abort(403, 'Only admin and the Production Manager can do this.');
        }
    }

    private function isAdmin(): bool
    {
        return auth()->user()->can('send_notifications');
    }

    private function hasFullProductionAccess(): bool
    {
        return $this->isAdmin()
            || auth()->user()->can('production.access')
            || auth()->user()->can('production.manager');
    }

    private function assignedStages(): array
    {
        return ProductionStageEmployee::stagesForUser(auth()->id());
    }

    private function canAccessStage(string $stage): bool
    {
        return $this->hasFullProductionAccess() || in_array($stage, $this->assignedStages(), true);
    }

    /** May work on the job where it is now. */
    private function canAccessJob(ProductionJob $job): bool
    {
        if ($this->hasFullProductionAccess()) {
            return true;
        }

        $stage = $job->current_stage;
        $mine = ProductionStageEmployee::where('stage', $stage)->where('user_id', auth()->id())->first();
        if (! $mine) {
            return false;
        }
        if ($mine->is_head) {
            return true;
        }

        $assigned = ProductionJobAssignment::ofTeam($stage)->where('job_id', $job->id)->pluck('user_id');

        return $assigned->isEmpty() || $assigned->contains(auth()->id());
    }

    /** May open the job and its files: everybody in a section it goes through, before and after their turn. */
    private function canViewJob(ProductionJob $job): bool
    {
        return $this->canAccessJob($job) || array_intersect($this->assignedStages(), $job->routeStages());
    }

    /** The finished job is rated by the Production Manager or the section that finished it. */
    private function canRateFinal(ProductionJob $job): bool
    {
        if ($job->current_stage !== 'completed' || $job->status === 'cancelled') {
            return false;
        }
        $before = $job->earlierStages();

        return $this->hasFullProductionAccess() || in_array(end($before), $this->assignedStages(), true);
    }

    /** Every section may ask for materials. The Production Manager issues them. */
    private function canRequestMaterials(ProductionJob $job): bool
    {
        return $job->isOpen() && $this->canAccessJob($job);
    }

    private function canIssueMaterials(ProductionJob $job): bool
    {
        return $this->canRequestMaterials($job) && $this->isProductionManager();
    }
}
