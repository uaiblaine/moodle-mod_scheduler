# The slot form reads the appointment note's draft id under the note's name, which the repeated editor never posts.
s~\$draftid = \$this->submitted_note_draftid\('appointmentnote_editor', \$i\);~\$draftid = file_get_submitted_draft_itemid('appointmentnote');~s;
