# Drop the guest refusal.
s{\n        if \(isguestuser\(\)\) \{\n            throw new \\moodle_exception\('noguest'\);\n        \}\n}{\n}s;
