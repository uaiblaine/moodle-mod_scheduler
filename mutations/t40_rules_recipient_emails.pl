# Recipient e-mail addresses are shown without the identity-field right.
s~return in_array\('email', \$identity, true\);~return true;~s;
