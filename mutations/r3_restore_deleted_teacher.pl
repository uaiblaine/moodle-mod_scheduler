# A slot of a deleted teacher is restored instead of skipped.
s~if \(!\$DB->record_exists\('user', \['id' => \$data->teacherid, 'deleted' => 0\]\)\) \{~if (false) \{~s;
