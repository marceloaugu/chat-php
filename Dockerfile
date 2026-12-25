FROM php:8.4-apache

# Instala dependências do sistema e extensões do PHP necessárias
RUN apt-get update && apt-get install -y \
    libcurl4-openssl-dev \
    libzip-dev \
    pkg-config \
    libssl-dev \
    && docker-php-ext-install pdo_mysql curl zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Configura limites de upload do PHP
RUN printf "upload_max_filesize=16M\npost_max_size=64M\n" > /usr/local/etc/php/conf.d/uploads.ini

# Habilita o mod_rewrite do Apache
RUN a2enmod rewrite

# Define diretório de trabalho
WORKDIR /var/www/html

# Copia os arquivos do projeto para o container
COPY . /var/www/html/

# Garante diretório de uploads e ajusta permissões para o Apache
RUN mkdir -p /var/www/html/uploads && chown -R www-data:www-data /var/www/html

EXPOSE 80
