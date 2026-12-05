FROM php:8.3-cli
RUN docker-php-ext-install mysqli
WORKDIR /app
COPY . .
ENV PORT=8080
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT} -t /app"]
