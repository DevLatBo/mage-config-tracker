define([
    'Magento_Ui/js/grid/listing'
], function (Listing) {
    'use strict';

    return Listing.extend({
        defaults: {
            template: 'Devlat_Settings/ui/grid/listing',
            totals: {},
            tracks: {
                totals: true,
            },
            imports: {
                totals: '${ $.provider }:data.totals'
            }
        }
    });
})
