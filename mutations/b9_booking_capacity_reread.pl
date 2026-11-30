# Drop the capacity re-read under the lock.
s~\n        if \(\$remaining >= 0 && \$remaining < \$requiredcapacity\) \{~\n        if (false) {~s;
