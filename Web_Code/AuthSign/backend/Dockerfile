# AuthSign backend node (local evaluation; same style as the team's Yii2 projects).
# The repository is mounted read-only at /repo (vendor/musab/authsign links to it);
# state lives in /var/authsign (0700, www-data), never in the code tree.
FROM yiisoftware/yii2-php:8.4-apache

ENV APP_WEB_ROOT=/repo/Web_Code/AuthSign/backend/web

RUN printf '%s\n' \
      '<VirtualHost *:80>' \
      '    DocumentRoot ${APP_WEB_ROOT}' \
      '    <Directory ${APP_WEB_ROOT}>' \
      '        Options -Indexes +FollowSymLinks' \
      '        AllowOverride None' \
      '        Require all granted' \
      '        FallbackResource /index.php' \
      '    </Directory>' \
      '    ErrorLog /proc/self/fd/2' \
      '    CustomLog /proc/self/fd/1 combined' \
      '</VirtualHost>' > /etc/apache2/sites-available/000-default.conf \
 && printf '%s\n' 'ServerTokens Prod' 'ServerSignature Off' > /etc/apache2/conf-enabled/zz-authsign.conf \
 && printf '%s\n' 'expose_php = Off' 'display_errors = Off' 'log_errors = On' 'zend.exception_ignore_args = On' 'session.use_strict_mode = 1' \
      > /usr/local/etc/php/conf.d/zz-authsign.ini \
 && install -d -o www-data -g www-data -m 0700 /var/authsign /var/authsign/runtime /var/authsign/cache
