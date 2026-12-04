<?php

namespace App\Services;

use App\Models\Submission\Submission;
use App\Models\User\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LimitManager extends Service {
    /*
    |--------------------------------------------------------------------------
    | Limit Manager
    |--------------------------------------------------------------------------
    |
    | Handles the checking of limits on objects
    |
    */

    /**********************************************************************************************

        LIMITS

    **********************************************************************************************/

    /**
     * checks all limits on an object.
     *
     * @param mixed $object
     * @param mixed $is_unlock
     *
     * @return bool
     */
    public function checkLimits($object, $is_unlock = false) {
        $limits = getLimits($object);
        if (!$limits || $limits->isEmpty()) {
            return true;
        }

        DB::beginTransaction();

        try {
            $user = Auth::user();
            if (!$user) {
                throw new \Exception('You must be logged in to complete this action.');
            }

            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $settings = $limits->first();
            if ($settings->is_unlocked && $user->unlockedLimits()->where('object_model', get_class($object))->where('object_id', $object->id)->lockForUpdate()->first()) {
                return $this->commitReturn(true);
            }

            if ($settings->is_unlocked && !$is_unlock && !$settings->is_auto_unlocked) {
                throw new \Exception(($object->displayName ?? $object->name).' requires manual unlocking!');
            }

            if ($is_unlock && !$settings->is_unlocked) {
                throw new \Exception('These requirements are checked each time you use this feature.');
            }

            $inventory = new InventoryManager;
            $itemCosts = [];
            $logData = 'Used in '.($object->displayName ?? $object->name).' limit requirements.';
            foreach ($limits as $limit) {
                $asset = $limit->limit;
                if (!$asset || ($limit->limit_type == 'currency' && !$asset->is_user_owned)) {
                    throw new \Exception('A requirement is currently unavailable.');
                }

                switch ($limit->limit_type) {
                    case 'prompt':
                        // check at least quantity of prompts has been approved
                        if (Submission::where('user_id', $user->id)->where('status', 'Approved')->where('prompt_id', $limit->limit_id)->count() < $limit->quantity) {
                            throw new \Exception('You have not completed the prompt '.$asset->displayName.' enough times to complete this action.');
                        }
                        break;
                    case 'item':
                        if ($user->items()->where('item_id', $limit->limit_id)->sum('count') < $limit->quantity) {
                            throw new \Exception('You do not have enough of the item '.$asset->displayName.' to complete this action.');
                        }

                        if ($limit->debit && $limit->quantity > 0) {
                            // key by item id
                            $quantity = ($itemCosts[$limit->limit_id]['quantity'] ?? 0) + $limit->quantity;
                            $stacks = $inventory->getDebitableStacks($user, $limit->limit_id, $quantity, true);
                            if (!$stacks) {
                                throw new \Exception('You do not have enough available copies of '.$asset->displayName.' to complete this action.');
                            }

                            $itemCosts[$limit->limit_id] = ['quantity' => $quantity, 'stacks' => $stacks];
                        }
                        break;
                    case 'currency':
                        if (DB::table('user_currencies')->where('user_id', $user->id)->where('currency_id', $limit->limit_id)->lockForUpdate()->value('quantity') < $limit->quantity) {
                            throw new \Exception('You do not have enough '.$asset->displayName.' to complete this action.');
                        }

                        if ($limit->debit && $limit->quantity > 0) {
                            $service = new CurrencyManager;
                            if (!$service->debitCurrency($user, null, 'Limit Requirements', $logData, $asset, $limit->quantity)) {
                                foreach ($service->errors()->getMessages()['error'] as $error) {
                                    flash($error)->error();
                                }
                                throw new \Exception('Currency could not be removed.');
                            }
                        }
                        break;
                    case 'dynamic':
                        if (!$this->checkDynamicLimit($limit, $user)) {
                            throw new \Exception('You do not meet the requirements to complete this action.');
                        }
                        break;
                }
            }

            foreach ($itemCosts as $cost) {
                foreach ($cost['stacks'] as $stack) {
                    if (!$inventory->debitStack($user, 'Limit Requirements', ['data' => $logData], $stack['stack'], $stack['quantity'])) {
                        throw new \Exception('Items could not be removed.');
                    }
                }
            }

            if ($settings->is_unlocked) {
                $user->unlockedLimits()->create([
                    'object_model' => get_class($object),
                    'object_id'    => $object->id,
                ]);
                // clear the unlocked limits relation so it will be reloaded next time
                $user->unsetRelation('unlockedLimits');
            }

            return $this->commitReturn(true);
        } catch (\Exception $e) {
            $this->setError('error', $e->getMessage());
        }

        return $this->rollbackReturn(false);
    }

    /**
     * checks a dynamic limit.
     *
     * @param mixed $limit
     * @param mixed $user
     */
    private function checkDynamicLimit($limit, $user) {
        try {
            return $limit->limit->evaluate();
        } catch (\Exception $e) {
            $this->setError('error', $e->getMessage());
        }
    }
}
