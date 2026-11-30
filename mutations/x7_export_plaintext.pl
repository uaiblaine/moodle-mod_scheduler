# Export notes are stripped of tags but not decoded back to text.
s~return html_entity_decode\(strip_tags\(\(string\) \$html\), ENT_QUOTES \| ENT_HTML5, 'UTF-8'\);~return strip_tags((string) \$html);~s;
