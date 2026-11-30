# The add-session action accepts a non-positive exclusivity.
s{if \(!empty\(\$data->exclusivityenable\) && \(\$data->exclusivity \?\? 0\) <= 0\) \{}{if (false) \{}s;
