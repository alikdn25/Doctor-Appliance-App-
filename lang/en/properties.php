<?php

return [
    'enter_manually' => 'Enter manually',
    'label_hints' => [
        'home' => 'Home',
        'rental' => 'Rental',
        'cottage' => 'Cottage',
        'office' => 'Office',
    ],
    'add' => 'Add property',
    'edit' => 'Edit property',
    'empty' => 'No properties yet.',
    'created' => 'Property added.',
    'updated' => 'Property saved.',
    'deleted' => 'Property deleted.',
    'delete' => 'Delete property',
    'confirm_delete' => 'Delete this property with all its appliances?',
    'has_jobs' => 'This property has jobs and cannot be deleted.',
    'primary' => 'Primary',
    'is_primary' => 'Primary property',
    'open_in_maps' => 'Open in Maps',
    'unit_prefix' => 'Unit :unit',
    'buzzer_prefix' => 'Buzzer :buzzer',
    'gate_code' => 'Gate / buzzer: :code',
    'site_contact' => 'Tenant',
    'call_site_contact' => 'Call the tenant',

    'fields' => [
        'label' => 'Label (e.g. Home, Rental)',
        'line1' => 'Street address',
        'line2' => 'Address line 2',
        'unit' => 'Unit / suite',
        'buzzer' => 'Buzzer',
        'city' => 'City',
        'region' => 'State / province / region',
        'postal_code' => 'ZIP / postal code',
        'country' => 'Country',
        'access_notes' => 'Access notes',
        'gate_code' => 'Gate / buzzer code',
        'site_contact_name' => 'Tenant name',
        'site_contact_phone' => 'Tenant phone',
        'occupant_phone' => 'Tenant phone',
        'occupant_email' => 'Tenant email',
    ],

    // Labels of the region and postal code fields per country (config/countries.php).
    'regions' => [
        'state' => 'State',
        'province' => 'Province',
        'county' => 'County',
        'region' => 'Region',
    ],
    'postals' => [
        'zip_code' => 'ZIP code',
        'postal_code' => 'Postal code',
        'postcode' => 'Postcode',
        'eircode' => 'Eircode',
    ],
    'invalid_postal' => 'Enter a valid :label.',

    'site_contact_hint' => 'For example a tenant, when the landlord or property manager pays.',
];
