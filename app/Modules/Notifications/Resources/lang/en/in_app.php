<?php

return [
    'types' => [
        'invitation_created' => ['title' => 'New care invitation', 'message' => 'You have a new invitation to join a care network.'],
        'invitation_accepted' => ['title' => 'Care invitation accepted', 'message' => 'Your care invitation was accepted.'],
        'invitation_rejected' => ['title' => 'Care invitation rejected', 'message' => 'Your care invitation was rejected.'],
        'caregiver_request_created' => ['title' => 'New care request', 'message' => 'You have a new request to join a care network.'],
        'caregiver_request_approved' => ['title' => 'Connection request approved', 'message' => 'The connection request was approved.'],
        'caregiver_request_rejected' => ['title' => 'Connection request rejected', 'message' => 'The connection request was rejected.'],
        'relationship_terminated' => ['title' => 'Care relationship terminated', 'message' => 'The care relationship was terminated.'],
        'medication_before_dose' => ['title' => 'Medication reminder', 'message' => 'A scheduled medication time is approaching.'],
        'medication_dose_due' => ['title' => 'Medication reminder', 'message' => 'A scheduled medication time has arrived.'],
        'medication_dose_missed' => ['title' => 'Medication reminder', 'message' => 'A scheduled medication dose was marked missed.'],
    ],
];
