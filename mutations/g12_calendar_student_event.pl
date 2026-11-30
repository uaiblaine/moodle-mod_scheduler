# remove_student_from_calendar leaves the student's own event.
s~\n        \$DB->delete_records\('event', \['eventtype' => \$this->get_student_eventtype\(\), 'userid' => \$studentid\]\);~~s;
