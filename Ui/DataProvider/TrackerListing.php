<?php

namespace Devlat\Settings\Ui\DataProvider;

use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;

class TrackerListing extends DataProvider
{
    /**
     * Including totals data (verified and total).
     * @return array
     */
    public function getData()
    {
        $data = parent::getData();

        $collection = $this->getSearchResult();
        $connection = $collection->getConnection();

        $select = $connection->select()
        ->from(
            $collection->getMainTable(),
            [
                'verified'  => new \Zend_Db_Expr('SUM(verified = 1)'),
                'total'     => new \Zend_Db_Expr('COUNT(*)')
            ]);
        $row = $connection->fetchRow($select);

        $data['totals'] = [
            'verified'  =>  (int)($row['verified'] ?? 0),
            'total'     =>  (int)($row['total'] ?? 0),
        ];

        return $data;
    }
}
