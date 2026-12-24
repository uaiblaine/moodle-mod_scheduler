# A restore shifts the mark of a reminder sent.
s~\$data\-\>emaildate \> 0 \? \$this\-\>apply_date_offset\(\$data\-\>emaildate\) \: \$data\-\>emaildate~\$this->apply_date_offset(\$data->emaildate)~s;
