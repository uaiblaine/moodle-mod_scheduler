# distribute reads isset: an unticked box still distributes.
s~if \(!empty\(\$formdata->distribute\)\) \{~if (isset(\$formdata->distribute)) \{~s;
