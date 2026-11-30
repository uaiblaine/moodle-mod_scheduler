# count_studentfiles() reads the notes setting instead of the uploads setting.
s~if \(!\$this->get_scheduler\(\)->uses_studentfiles\(\)\) \{\n            return 0;~if (!\$this->get_scheduler()->uses_studentnotes()) \{\n            return 0;~s;
