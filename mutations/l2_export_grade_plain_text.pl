# The export writes the grade field as HTML.
s~return \$this->plain_text\(\$this->renderer->format_grade\(\$slot->get_scheduler\(\), \$appointment->grade\)\);~return \$this->renderer->format_grade(\$slot->get_scheduler(), \$appointment->grade);~s;
