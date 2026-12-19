FROM wordpress:php8.3-apache

# WP-CLI for first-start setup and the cron service.
RUN curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
 && chmod +x /usr/local/bin/wp

# The plugin ships inside the image; wp-content stays in a volume, so it is
# copied in on every start (see factchecker-setup.sh).
COPY plugin/cross-source-fact-check /usr/src/cross-source-fact-check
COPY docker/factchecker-setup.sh /usr/local/bin/factchecker-setup.sh
RUN chmod +x /usr/local/bin/factchecker-setup.sh

ENTRYPOINT ["factchecker-setup.sh"]
CMD ["apache2-foreground"]
