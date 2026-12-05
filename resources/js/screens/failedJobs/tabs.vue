<template>
    <ul class="nav nav-pills card-bg-secondary">
        <li class="nav-item">
            <router-link class="nav-link text-decoration-none" active-class="" exact-active-class="active" :to="{ name: 'failed-jobs' }">
                Jobs
            </router-link>
        </li>

        <li class="nav-item">
            <router-link class="nav-link text-decoration-none" active-class="" exact-active-class="active" :to="{ name: 'failed-groups' }">
                Groups
            </router-link>
        </li>
    </ul>
</template>
