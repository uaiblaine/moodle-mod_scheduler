# The slot save stores an exclusivity of zero.
s~if \(!empty\(\$data->exclusivityenable\) && \(\$data->exclusivity \?\? 0\) <= 0\) \{\n            throw new moodle_exception\('exclusivitypositive', 'scheduler'\);\n        \}~~s;
