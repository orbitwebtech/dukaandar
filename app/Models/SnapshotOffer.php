<?php

namespace App\Models;

use LogicException;

/**
 * Offers Phase 3: an offer rebuilt from the terms an order saved it with (App\Support\OfferSnapshot::hydrate()), so the
 * offer engine can judge the order on its saved terms. Never saved and read-only: save / update / delete throw. Its
 * relations (targets, getTargets, tiers with rewardProduct / rewardVariant) are all set when it is built; reading one that
 * was not set throws instead of loading the LIVE offer's rows.
 */
class SnapshotOffer extends Offer
{
    protected $table = 'offers';

    public function save(array $options = [])
    {
        throw new LogicException('A saved offer snapshot is read-only and is never saved.');
    }

    public function update(array $attributes = [], array $options = [])
    {
        throw new LogicException('A saved offer snapshot is read-only and is never updated.');
    }

    public function delete()
    {
        throw new LogicException('A saved offer snapshot is read-only and is never deleted.');
    }

    /** The relations' foreign key is the offers table's (not "snapshot_offer_id"). */
    public function getForeignKey()
    {
        return 'offer_id';
    }

    protected function getRelationshipFromMethod($method)
    {
        throw new LogicException("A saved offer snapshot has no live relations: \"{$method}\" was not set when it was built.");
    }
}
